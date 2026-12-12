<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * Hardware detection + device resolution.
 *
 * Honest scope: PHP has no CUDA/ROCm bindings, so "GPU support" in this
 * package means *routing ML work to a GPU*, not executing kernels in-process.
 *
 *   native driver  -> CPU by design (poppler is C, already ~10 ms/page)
 *   docling-serve  -> runs on whatever the server was started with, e.g.
 *                     `docling-serve run --device cuda`
 *   ext-ffi        -> possible escape hatch: load libonnxruntime + CUDA EP,
 *                     see MlEngineInterface for the plug point
 *
 * Resolution helper so callers can auto-pick: cuda > mps > cpu.
 */
final class Device
{
    public const AUTO = 'auto';
    public const CPU = 'cpu';
    public const CUDA = 'cuda';
    public const MPS = 'mps';

    private static ?array $cache = null;

    /**
     * @return array{cuda:bool,cuda_name:?string,metal:bool,resolved:string}
     */
    public static function detect(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $cudaName = self::detectCuda();
        $metal = self::detectMetal();

        $resolved = match (true) {
            $cudaName !== null => self::CUDA,
            $metal => self::MPS,
            default => self::CPU,
        };

        return self::$cache = [
            'cuda' => $cudaName !== null,
            'cuda_name' => $cudaName,
            'metal' => $metal,
            'resolved' => $resolved,
        ];
    }

    /**
     * Turn "auto" into a concrete device string.
     */
    public static function resolve(string $device): string
    {
        $device = strtolower(trim($device));

        if ($device === '' || $device === self::AUTO) {
            return self::detect()['resolved'];
        }

        if (str_starts_with($device, 'cuda')) {
            return $device;
        }

        if ($device === self::MPS || $device === 'metal') {
            return self::MPS;
        }

        return self::CPU;
    }

    public static function hasGpu(): bool
    {
        $detected = self::detect();

        return $detected['cuda'] || $detected['metal'];
    }

    public static function summary(): string
    {
        $detected = self::detect();

        if ($detected['cuda']) {
            return 'CUDA: ' . ($detected['cuda_name'] ?? 'unknown GPU');
        }

        if ($detected['metal']) {
            return 'Metal (Apple Silicon)';
        }

        return 'CPU only';
    }

    private static function detectCuda(): ?string
    {
        if (!Process::available('nvidia-smi')) {
            return null;
        }

        try {
            $output = Process::run(
                ['nvidia-smi', '--query-gpu=name', '--format=csv,noheader'],
                null,
                5
            );
        } catch (\Throwable) {
            return null;
        }

        $name = trim(strtok($output, "\n") ?: '');

        return $name === '' ? null : $name;
    }

    private static function detectMetal(): bool
    {
        return PHP_OS_FAMILY === 'Darwin' && php_uname('m') === 'arm64';
    }
}
