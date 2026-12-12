<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

use DoclingPhp\Exception\ConversionException;

/**
 * Tiny, dependency-free process runner.
 *
 * Why not shell_exec()? exec/shell_exec are frequently disabled in shared
 * hosting and always allocate the entire stdout in memory. Here we:
 *  - resolve binaries by scanning PATH (no shell, no shell_exec)
 *  - stream stdout/stderr with select() so huge outputs never deadlock
 *  - enforce a hard timeout and kill the child
 */
final class Process
{
    /** @var array<string,string|null> */
    private static array $resolved = [];

    public static function which(string $binary): ?string
    {
        if (array_key_exists($binary, self::$resolved)) {
            return self::$resolved[$binary];
        }

        if (str_contains($binary, DIRECTORY_SEPARATOR)) {
            return self::$resolved[$binary] = is_file($binary) ? $binary : null;
        }

        $searchPath = (string) getenv('PATH');
        $directories = array_filter(array_merge(
            explode(PATH_SEPARATOR, $searchPath),
            ['/usr/local/bin', '/opt/homebrew/bin', '/usr/bin', '/bin']
        ));

        foreach ($directories as $directory) {
            $candidate = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binary;

            if (is_file($candidate) && is_executable($candidate)) {
                return self::$resolved[$binary] = $candidate;
            }
        }

        return self::$resolved[$binary] = null;
    }

    public static function available(string $binary): bool
    {
        return self::which($binary) !== null;
    }

    public static function availableAny(string ...$binaries): bool
    {
        foreach ($binaries as $binary) {
            if (self::available($binary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run a command and return its stdout.
     *
     * @param list<string> $command argv form, e.g. ['pdftotext', '-layout', 'a.pdf', '-']
     *
     * @throws ConversionException on spawn failure, non-zero exit or timeout
     */
    public static function run(array $command, ?string $stdin = null, int $timeout = 60): string
    {
        [$stdout] = self::execute($command, $stdin, $timeout);

        return $stdout;
    }

    /**
     * @param list<string> $command
     *
     * @return array{0:string,1:string} [stdout, stderr]
     */
    public static function execute(array $command, ?string $stdin = null, int $timeout = 60): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new ConversionException(sprintf('Unable to spawn "%s".', implode(' ', $command)));
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }

        fclose($pipes[0]);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(1, $timeout);
        $exitCode = -1;

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;

            if (@stream_select($read, $write, $except, 0, 200_000) === false) {
                break;
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);

                if ($chunk === false || $chunk === '') {
                    continue;
                }

                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }

            $status = proc_get_status($process);

            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                throw new ConversionException(sprintf(
                    '"%s" timed out after %d s.',
                    implode(' ', $command),
                    $timeout
                ));
            }
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if ($exitCode !== 0 && $exitCode !== -1) {
            throw new ConversionException(sprintf(
                '"%s" failed with exit code %d: %s',
                implode(' ', $command),
                $exitCode,
                trim($stderr) !== '' ? trim($stderr) : '(no stderr)'
            ));
        }

        return [$stdout, $stderr];
    }
}
