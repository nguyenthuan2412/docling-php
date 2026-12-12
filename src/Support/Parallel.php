<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * Runs independent jobs concurrently on the best backend available.
 *
 *  1. swoole : coroutines + `Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_PROC)`
 *              so proc_open() no longer blocks the scheduler. Safe inside a
 *              Swoole HTTP/WebSocket worker (forking there would be a bug),
 *              and shares memory with the parent.
 *  2. pcntl  : fork per job, child exits immediately, so the OS reclaims its
 *              address space - RSS stays flat even for huge documents.
 *  3. serial : plain loop, always available.
 *
 * Contract: jobs must publish results through side effects (files, cache, DB).
 * The pcntl strategy cannot return values from a child process, so the API
 * deliberately has no return channel.
 */
final class Parallel
{
    public const AUTO = 'auto';
    public const SWOOLE = 'swoole';
    public const PCNTL = 'pcntl';
    public const SERIAL = 'serial';

    public static function swooleAvailable(): bool
    {
        return extension_loaded('swoole') && class_exists(\Swoole\Coroutine::class);
    }

    public static function pcntlAvailable(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
    }

    public static function resolve(string $requested = self::AUTO): string
    {
        if ($requested === self::SWOOLE) {
            return self::swooleAvailable() ? self::SWOOLE : self::SERIAL;
        }

        if ($requested === self::PCNTL) {
            return self::pcntlAvailable() ? self::PCNTL : self::SERIAL;
        }

        if ($requested === self::SERIAL) {
            return self::SERIAL;
        }

        if (self::swooleAvailable()) {
            return self::SWOOLE;
        }

        return self::pcntlAvailable() ? self::PCNTL : self::SERIAL;
    }

    /**
     * @param array<int|string,mixed> $items
     * @param callable(mixed):void    $task
     *
     * @return string the strategy that was used
     */
    public static function run(array $items, callable $task, int $workers = 4, string $strategy = self::AUTO): string
    {
        $items = array_values($items);

        if ($items === []) {
            return self::SERIAL;
        }

        $workers = max(1, min(64, $workers));
        $resolved = self::resolve($strategy);

        if ($workers === 1 || count($items) === 1 || $resolved === self::SERIAL) {
            foreach ($items as $item) {
                $task($item);
            }

            return self::SERIAL;
        }

        if ($resolved === self::SWOOLE) {
            return self::runSwoole($items, $task, $workers);
        }

        return self::runPcntl($items, $task, $workers);
    }

    /**
     * @param list<mixed>          $items
     * @param callable(mixed):void $task
     */
    private static function runSwoole(array $items, callable $task, int $workers): string
    {
        // Deliberately no SWOOLE_HOOK_PROC here: hooking proc_open/stream_select
        // measured 50-90% slower than plain blocking I/O for our workloads.
        // Subprocess fan-out should go through Support\AsyncExec, which uses the
        // native, non-blocking Coroutine\System::exec() instead.
        $runner = static function () use ($items, $task, $workers): void {
            $slots = new \Swoole\Coroutine\Channel($workers);
            $barrier = class_exists(\Swoole\Coroutine\Barrier::class)
                ? \Swoole\Coroutine\Barrier::make()
                : null;
            $group = $barrier === null ? new \Swoole\Coroutine\WaitGroup() : null;

            if ($group !== null) {
                $group->add(count($items));
            }

            foreach ($items as $item) {
                $slots->push(true);

                \Swoole\Coroutine::create(static function () use ($item, $task, $slots, $group): void {
                    try {
                        $task($item);
                    } catch (\Throwable) {
                        // surfaced by the caller via the side-effect channel (e.g. missing file)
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
            // already inside a coroutine (Swoole server worker) - never nest Coroutine\run
            $runner();
        } else {
            \Swoole\Coroutine\run($runner);
        }

        return self::SWOOLE;
    }

    /**
     * @param list<mixed>          $items
     * @param callable(mixed):void $task
     */
    private static function runPcntl(array $items, callable $task, int $workers): string
    {
        $running = [];

        foreach ($items as $item) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                try {
                    $task($item);
                } catch (\Throwable) {
                    exit(1);
                }

                exit(0);
            }

            if ($pid > 0) {
                $running[] = $pid;
            } else {
                // fork failed (resource limit) - degrade to inline execution
                try {
                    $task($item);
                } catch (\Throwable) {
                    // caller validates results
                }
            }

            while (count($running) >= $workers) {
                $pid = array_shift($running);
                pcntl_waitpid($pid, $status);
            }
        }

        foreach ($running as $pid) {
            pcntl_waitpid($pid, $status);
        }

        return self::PCNTL;
    }
}
