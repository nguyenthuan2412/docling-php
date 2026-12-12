<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

use DoclingPhp\Exception\ConversionException;

/**
 * Runs external commands concurrently and captures each stdout into a file.
 *
 * Why not just Parallel::run()? Because of how Swoole works:
 *
 *   - Hooked streams (SWOOLE_HOOK_PROC) make our proc_open/stream_select loop
 *     yield on every read. Measured cost: +50-90% on this workload.
 *   - Coroutine\System::exec() is implemented in C, returns the full output in
 *     one shot and never blocks the scheduler. That is the fast path.
 *
 * So subprocess fan-out goes through here; Parallel::run() stays for pure PHP
 * jobs.
 */
final class AsyncExec
{
    /**
     * @param list<array{argv:list<string>,file:string,pre?:list<string>,timeout?:int}> $jobs
     *
     * @return string strategy used
     */
    public static function runToFiles(array $jobs, int $workers = 4, string $strategy = Parallel::AUTO): string
    {
        if ($jobs === []) {
            return Parallel::SERIAL;
        }

        $workers = max(1, min(64, $workers));
        $resolved = Parallel::resolve($strategy);

        if ($workers === 1 || count($jobs) === 1 || $resolved === Parallel::SERIAL) {
            foreach ($jobs as $job) {
                self::runInline($job);
            }

            return Parallel::SERIAL;
        }

        if ($resolved === Parallel::SWOOLE) {
            return self::runSwoole($jobs, $workers);
        }

        return self::runPcntl($jobs, $workers);
    }

    /**
     * @param array{argv:list<string>,file:string,pre?:list<string>,timeout?:int} $job
     */
    private static function runInline(array $job): void
    {
        $timeout = $job['timeout'] ?? 120;

        try {
            if (isset($job['pre']) && $job['pre'] !== []) {
                Process::run($job['pre'], null, $timeout);
            }

            $output = Process::run($job['argv'], null, $timeout);

            if ($output !== '') {
                file_put_contents($job['file'], $output);
            }
        } catch (ConversionException) {
            // leave the output file empty; the caller validates it
        }
    }

    /**
     * @param list<array{argv:list<string>,file:string,pre?:list<string>,timeout?:int}> $jobs
     */
    private static function runPcntl(array $jobs, int $workers): string
    {
        $running = [];

        foreach ($jobs as $job) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                self::runInline($job);
                exit(0);
            }

            if ($pid > 0) {
                $running[] = $pid;
            } else {
                self::runInline($job);
            }

            while (count($running) >= $workers) {
                pcntl_waitpid(array_shift($running), $status);
            }
        }

        foreach ($running as $pid) {
            pcntl_waitpid($pid, $status);
        }

        return Parallel::PCNTL;
    }

    /**
     * @param list<array{argv:list<string>,file:string,pre?:list<string>,timeout?:int}> $jobs
     */
    private static function runSwoole(array $jobs, int $workers): string
    {
        $runner = static function () use ($jobs, $workers): void {
            $slots = new \Swoole\Coroutine\Channel($workers);
            $barrier = class_exists(\Swoole\Coroutine\Barrier::class)
                ? \Swoole\Coroutine\Barrier::make()
                : null;
            $group = $barrier === null ? new \Swoole\Coroutine\WaitGroup() : null;

            if ($group !== null) {
                $group->add(count($jobs));
            }

            foreach ($jobs as $job) {
                $slots->push(true);

                \Swoole\Coroutine::create(static function () use ($job, $slots, $group): void {
                    try {
                        if (isset($job['pre']) && $job['pre'] !== []) {
                            \Swoole\Coroutine\System::exec(self::toShell($job['pre']));
                        }

                        $result = \Swoole\Coroutine\System::exec(self::toShell($job['argv']));

                        if (is_array($result) && ($result['code'] ?? 1) === 0 && isset($result['output'])) {
                            file_put_contents($job['file'], (string) $result['output']);
                        }
                    } finally {
                        $slots->pop();

                        if ($group !== null) {
                            $group->done();
                        }
                    }
                });
            }

            if ($barrier !== null) {
                \Swoole\Coroutine\Barrier::wait($barrier);
            } elseif ($group !== null) {
                $group->wait();
            }
        };

        if (\Swoole\Coroutine::getCid() > 0) {
            $runner();
        } else {
            \Swoole\Coroutine\run($runner);
        }

        return Parallel::SWOOLE;
    }

    /**
     * @param list<string> $argv
     */
    private static function toShell(array $argv): string
    {
        return implode(' ', array_map(static fn (string $part): string => escapeshellarg($part), $argv));
    }
}
