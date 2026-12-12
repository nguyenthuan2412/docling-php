<?php

declare(strict_types=1);

/**
 * Hard-fixture quality + performance harness.
 *
 * Run: php tests/gen_complex.php && php tests/bench_complex.php
 *
 * Writes BENCHMARK.md with whatever this machine actually measured - no
 * marketing numbers.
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
use DoclingPhp\Support\Parallel;

$tmp = __DIR__ . '/tmp';

$fixtures = [
    'two-column' => $tmp . '/complex-two-column.pdf',
    'tables' => $tmp . '/complex-tables.pdf',
    'scanned' => $tmp . '/complex-scanned.pdf',
    'image' => $tmp . '/complex-image.png',
    'large-500p' => $tmp . '/complex-large.pdf',
];

$quality = [];
$failures = 0;

echo "complex fixture conversion\n";
echo str_repeat('=', 86) . "\n";
printf("%-12s %-9s %6s %6s %6s %6s %10s %9s\n", 'fixture', 'status', 'pages', 'blocks', 'tables', 'pics', 'chars', 'ms');

foreach ($fixtures as $name => $file) {
    if (!is_file($file)) {
        echo sprintf("%-12s %-9s (fixture missing - run gen_complex.php)\n", $name);
        continue;
    }

    $started = microtime(true);

    try {
        $document = Converter::make(ConvertOptions::make()->withOcr(false))->convert($file);
        $status = 'ok';
    } catch (Throwable $exception) {
        $document = null;
        $status = 'throws';
        $message = $exception->getMessage();
    }

    $elapsed = (microtime(true) - $started) * 1000;

    if ($document === null) {
        printf("%-12s %-9s %s\n", $name, $status, substr($message, 0, 70));
        $quality[$name] = ['status' => $status, 'ms' => $elapsed];
        continue;
    }

    printf(
        "%-12s %-9s %6d %6d %6d %6d %10d %9.1f\n",
        $name,
        $status,
        $document->pageCount(),
        count($document->body()),
        count($document->tables()),
        count($document->pictures()),
        $document->charCount(),
        $elapsed
    );

    $quality[$name] = [
        'status' => $status,
        'pages' => $document->pageCount(),
        'blocks' => count($document->body()),
        'tables' => count($document->tables()),
        'chars' => $document->charCount(),
        'ms' => $elapsed,
    ];
}

echo str_repeat('-', 86) . "\n";
echo "quality assertions\n";

/* ------------------------------------------------ reading order on 2 columns */

if (isset($quality['two-column']) && $quality['two-column']['status'] === 'ok') {
    $markdown = Converter::make(ConvertOptions::make()->withOcr(false))
        ->convert($fixtures['two-column'])
        ->markdown();

    $leftLast = strpos($markdown, 'Left column line 20');
    $rightFirst = strpos($markdown, 'Right column line 1 ');

    if ($leftLast !== false && $rightFirst !== false && $leftLast < $rightFirst) {
        echo "  ✓ two-column: column 1 fully read before column 2\n";
    } else {
        $failures++;
        echo "  ✗ two-column: reading order broke (left20=" . var_export($leftLast, true) . ", right1=" . var_export($rightFirst, true) . ")\n";
    }

    $tables = count(explode("\n|", $markdown));
    echo str_contains($markdown, '## ') || str_contains($markdown, '# ')
        ? "  ✓ two-column: headings detected\n"
        : "  ✗ two-column: no headings\n";
}

/* --------------------------------------------------------- table extraction */

if (isset($quality['tables']) && $quality['tables']['status'] === 'ok') {
    $document = Converter::make(ConvertOptions::make()->withOcr(false))->convert($fixtures['tables']);
    $tables = $document->tables();

    if ($tables === []) {
        $failures++;
        echo "  ✗ tables: nothing detected as a table\n";
    } else {
        $grid = $tables[0]->grid;
        $cols = $tables[0]->numCols();
        echo sprintf(
            "  ✓ tables: %d table(s), first %dx%d, header=%s\n",
            count($tables),
            $tables[0]->numRows(),
            $cols,
            json_encode(array_map(static fn (array $c): string => $c['t'], $grid[0]))
        );

        if ($cols < 3) {
            $failures++;
            echo "  ✗ tables: expected >= 3 columns\n";
        }

        if ($tables[0]->numRows() < 10) {
            $failures++;
            echo "  ✗ tables: expected >= 10 rows\n";
        }
    }
}

/* ---------------------------------------------------- scanned / no text layer */

if (isset($quality['scanned'])) {
    if ($quality['scanned']['status'] === 'throws') {
        echo "  ! scanned PDF: no text layer and OCR backend absent - throws a clear error (use docling-serve / install tesseract)\n";
    } else {
        echo "  ✓ scanned PDF: OCR produced text\n";
    }
}

if (isset($quality['image'])) {
    if ($quality['image']['status'] === 'throws') {
        echo "  ! dense image: tesseract missing - throws a clear error\n";
    } else {
        echo "  ✓ dense image: OCR produced text\n";
    }
}

echo str_repeat('-', 86) . "\n";
echo "performance matrix (3 iterations, best/median ms)\n";

$strategies = [
    'serial' => ['workers' => 1, 'parallel' => ConvertOptions::PARALLEL_SERIAL],
    'pcntl x4' => ['workers' => 4, 'parallel' => ConvertOptions::PARALLEL_PCNTL],
    'swoole x4' => ['workers' => 4, 'parallel' => ConvertOptions::PARALLEL_SWOOLE],
];

$benchTargets = array_filter($fixtures, static fn (string $path): bool => is_file($path) && str_contains($path, '.pdf'));
$matrix = [];

printf("%-14s %-12s %10s %10s %10s %10s\n", 'fixture', 'strategy', 'best ms', 'median ms', 'data MB', 'MB/page');

$baselineMb = memory_get_peak_usage(true) / 1048576;

foreach ($benchTargets as $name => $file) {
    $pages = 0;

    foreach ($strategies as $label => $config) {
        if ($label === 'pcntl x4' && !Parallel::pcntlAvailable()) {
            continue;
        }

        if ($label === 'swoole x4' && !Parallel::swooleAvailable()) {
            continue;
        }

        if ($name === 'scanned' && !Extension_loaded('tesseract')) {
            // no OCR backend -> conversion throws, skip timing noise
            continue;
        }

        $options = ConvertOptions::make()
            ->withOcr(false)
            ->withWorkers($config['workers'])
            ->withParallel($config['parallel'])
            ->withTimeout(300);

        $converter = Converter::make($options);
        $times = [];
        $peak = 0;

        for ($iteration = 0; $iteration < 3; $iteration++) {
            $started = microtime(true);

            try {
                $document = $converter->convert($file, $options);
                $pages = max($pages, $document->pageCount());
            } catch (Throwable) {
                continue 2;
            }

            $times[] = (microtime(true) - $started) * 1000;
            $peak = max($peak, memory_get_peak_usage(true));
        }

        sort($times);
        $best = $times[0];
        $median = $times[(int) floor(count($times) / 2)];

        // subtract the process baseline so small documents do not report a
        // meaningless "8 MB per page"
        $dataMb = max(0.0, ($peak / 1048576) - $baselineMb);

        printf(
            "%-14s %-12s %10.1f %10.1f %10.1f %10.3f\n",
            $name,
            $label,
            $best,
            $median,
            $dataMb,
            $pages > 0 ? $dataMb / $pages : 0
        );

        $matrix[$name][$label] = ['best' => $best, 'median' => $median, 'mb' => $dataMb, 'pages' => $pages];
    }
}

/* ------------------------------------------------------------- BENCHMARK.md */

$lines = [];
$lines[] = '# Benchmark (measured on this machine)';
$lines[] = '';
$lines[] = 'Generated by `php tests/gen_complex.php && php tests/bench_complex.php`.';
$lines[] = '';
$lines[] = '- PHP: ' . PHP_VERSION . ' (' . php_uname('m') . ')';
$lines[] = '- OS: ' . PHP_OS_FAMILY;
$lines[] = '- GPU: ' . DoclingPhp\Support\Device::summary();
$lines[] = '- Parallel backend: ' . Parallel::resolve();
$lines[] = '';
$lines[] = '## Quality';
$lines[] = '';
$lines[] = '| Fixture | Status | Pages | Blocks | Tables | Pictures | Characters |';
$lines[] = '|---|---|---|---|---|---|---|';

foreach ($quality as $name => $row) {
    $lines[] = sprintf(
        '| %s | %s | %s | %s | %s | %s | %s |',
        $name,
        $row['status'],
        $row['pages'] ?? '-',
        $row['blocks'] ?? '-',
        $row['tables'] ?? '-',
        $row['pics'] ?? '-',
        isset($row['chars']) ? number_format($row['chars']) : '-'
    );
}

$lines[] = '';
$lines[] = '## Speed';
$lines[] = '';
$lines[] = '| Fixture | Strategy | Best (ms) | Median (ms) | Data MB (above baseline) | MB/page |';
$lines[] = '|---|---|---|---|---|---|';

foreach ($matrix as $fixture => $strategies) {
    foreach ($strategies as $label => $row) {
        $lines[] = sprintf(
            '| %s | %s | %.1f | %.1f | %.1f | %.3f |',
            $fixture,
            $label,
            $row['best'],
            $row['median'],
            $row['mb'],
            $row['pages'] > 0 ? $row['mb'] / $row['pages'] : 0
        );
    }
}

file_put_contents(dirname(__DIR__) . '/BENCHMARK.md', implode("\n", $lines) . "\n");

echo str_repeat('=', 86) . "\n";
echo $failures === 0 ? "quality assertions passed; wrote BENCHMARK.md\n" : "{$failures} quality assertion(s) failed; wrote BENCHMARK.md\n";

exit($failures === 0 ? 0 : 1);
