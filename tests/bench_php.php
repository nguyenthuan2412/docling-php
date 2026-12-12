<?php

declare(strict_types=1);

/**
 * PHP side of the head-to-head benchmark. Emits JSON for tests/compare.php.
 *
 * Fairness knobs (env):
 *   BENCH_REPEAT  how many timed conversions per document (default 1)
 *   BENCH_WARMUP  "0" disables the warm-up pass (default: enabled)
 *
 * Peak RSS comes from getrusage(ru_maxrss) - the same source Python's
 * resource.getrusage() uses, so the numbers are directly comparable.
 *
 * Usage: php tests/bench_php.php file1.pdf [file2.pdf ...]
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'DoclingPhp\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;

function peakMb(): float
{
    $usage = getrusage();
    $value = (float) ($usage['ru_maxrss'] ?? 0);

    return round(PHP_OS_FAMILY === 'Darwin' ? $value / 1048576 : $value / 1024, 1);
}

$repeat = max(1, (int) (getenv('BENCH_REPEAT') ?: 1));
$warmup = getenv('BENCH_WARMUP') !== '0';

$files = array_values(array_filter(array_slice($argv, 1), 'is_file'));

// Same pipeline on both sides: text + table structure, no OCR, single thread.
$options = ConvertOptions::make()
    ->withOcr(false)
    ->withTableStructure(true)
    ->withLayout(ConvertOptions::LAYOUT_HEURISTIC)
    ->withWorkers(1);

$converter = Converter::make($options);

if ($warmup) {
    foreach ($files as $file) {
        try {
            $converter->convert($file, $options);
        } catch (Throwable) {
            // warm-up failures are irrelevant; the timed pass reports them
        }
    }
}

$documents = [];

foreach ($files as $file) {
    $times = [];
    $chars = 0;
    $normalized = '';
    $tables = 0;
    $texts = 0;
    $pages = 0;
    $error = null;

    for ($iteration = 0; $iteration < $repeat; $iteration++) {
        $started = microtime(true);

        try {
            $document = $converter->convert($file, $options);
            $markdown = $document->markdown();
            $chars = strlen($markdown);
            $tables = count($document->tables());
            $texts = count($document->texts());
            $pages = $document->pageCount();
            // syntax-stripped content: proves both engines extracted the same words
            $normalized = (string) preg_replace('/[^A-Za-z0-9]+/', '', $markdown);
            $error = null;
        } catch (Throwable $exception) {
            $error = get_class($exception) . ': ' . $exception->getMessage();
        }

        $times[] = microtime(true) - $started;
    }

    sort($times);

    $documents[basename($file)] = [
        'min_s' => round($times[0], 4),
        'median_s' => round($times[intdiv(count($times), 2)], 4),
        'max_s' => round($times[count($times) - 1], 4),
        'chars' => $chars,
        'norm_chars' => strlen($normalized),
        'norm_hash' => substr(md5($normalized), 0, 12),
        'texts' => $texts,
        'tables' => $tables,
        'pages' => $pages,
        'peak_mb' => peakMb(),
        'error' => $error,
    ];
}

echo json_encode([
    'engine' => 'docling-php',
    'runtime' => 'PHP ' . PHP_VERSION,
    'config' => [
        'ocr' => false,
        'table_structure' => true,
        'layout' => 'heuristic',
        'workers' => 1,
        'repeat' => $repeat,
        'warmup' => $warmup,
    ],
    'device' => \DoclingPhp\Support\Device::summary(),
    'peak_mb' => peakMb(),
    'documents' => $documents,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
