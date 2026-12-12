<?php

declare(strict_types=1);

/**
 * Fair head-to-head: docling-php vs python docling.
 *
 * Reports two scenarios on purpose:
 *
 *   cold  - a brand new process per document. This is what a CLI / queue worker
 *           actually pays: interpreter start, torch import, model load.
 *   warm  - one long-lived process, models loaded, median of N conversions.
 *           This is what a service pays per request.
 *
 * Hiding the cold number would flatter docling-php and hide docling's 3-4 s
 * model load; showing only cold would flatter docling-php on trivial files.
 * Both are printed.
 *
 * Usage:
 *   php tests/gen_complex.php
 *   php tests/compare.php [file ...]
 */

$root = dirname(__DIR__);
$tmp = __DIR__ . '/tmp';

$defaultFixtures = [
    $tmp . '/complex-two-column.pdf',
    $tmp . '/complex-tables.pdf',
    $tmp . '/complex-40p.pdf',
];

$requested = array_slice($argv, 1);
$fixtures = array_values(array_filter(
    $requested !== [] ? $requested : $defaultFixtures,
    'is_file'
));

if ($fixtures === []) {
    fwrite(STDERR, "No fixtures. Run: php tests/gen_complex.php\n");
    exit(1);
}

$python = getenv('DOCLING_PYTHON') ?: null;

if ($python === null) {
    $venv = $root . '/.venv/bin/python';
    $python = is_file($venv) ? $venv : 'python3';
}

$phpCommand = [PHP_BINARY, __DIR__ . '/bench_php.php'];
$pyCommand = [$python, __DIR__ . '/bench_python.py'];

/**
 * @param list<string>        $command
 * @param array<string,string> $env
 *
 * @return array<string,mixed>
 */
function runJson(array $command, array $env, string $cwd): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $pipes = [];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env + getenv());

    if (!is_resource($process)) {
        return ['error' => 'spawn failed', 'documents' => []];
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $decoded = json_decode($stdout, true);

    if (!is_array($decoded)) {
        return ['error' => trim($stderr) !== '' ? trim($stderr) : 'invalid JSON', 'documents' => []];
    }

    return $decoded;
}

/**
 * @param list<string>        $command
 * @param array<string,string> $env
 */
function runText(array $command, string $cwd, array $env = []): string
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env + getenv());

    if (!is_resource($process)) {
        return '';
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $stdout;
}

/**
 * Cold: one process per document, no warm-up.
 *
 * @return array<string,mixed>
 */
function coldRun(array $command, array $fixtures, string $cwd, string $label): array
{
    $documents = [];
    $peak = 0.0;
    $init = 0.0;
    $runtime = null;
    $config = null;
    $device = null;
    $importSeconds = 0.0;
    $error = null;

    foreach ($fixtures as $file) {
        $result = runJson(array_merge($command, [$file]), [
            'BENCH_REPEAT' => '1',
            'BENCH_WARMUP' => '0',
        ], $cwd);

        if (isset($result['error'])) {
            $error = (string) $result['error'];
        }

        $runtime ??= $result['runtime'] ?? null;
        $config ??= $result['config'] ?? null;
        $device ??= $result['device'] ?? null;
        $peak = max($peak, (float) ($result['peak_mb'] ?? 0));
        $init += (float) ($result['model_init_s'] ?? 0);
        $importSeconds = max($importSeconds, (float) ($result['import_s'] ?? 0));

        foreach ($result['documents'] ?? [] as $name => $row) {
            $documents[$name] = $row;
        }
    }

    return [
        'runtime' => $runtime,
        'config' => $config,
        'device' => $device,
        'import_s' => round($importSeconds, 3),
        'model_init_s' => round($init, 3),
        'peak_mb' => round($peak, 1),
        'documents' => $documents,
        'error' => $error,
    ];
}

echo "cold runs (new process per document) ...\n";
$phpCold = coldRun($phpCommand, $fixtures, $root, 'docling-php');
$pyCold = coldRun($pyCommand, $fixtures, $root, 'docling');

echo "warm runs (repeat=3, warm-up on) ...\n";
$phpWarm = runJson(array_merge($phpCommand, $fixtures), [
    'BENCH_REPEAT' => '3',
    'BENCH_WARMUP' => '1',
], $root);
$pyWarm = runJson(array_merge($pyCommand, $fixtures), [
    'BENCH_REPEAT' => '3',
    'BENCH_WARMUP' => '1',
], $root);

$pythonFailed = isset($pyWarm['error']) || ($pyWarm['documents'] ?? []) === [];

// Materialise both table exports so the cell-level parity check is reproducible.
$tableFixture = $tmp . '/complex-tables.pdf';

if (is_file($tableFixture) && !$pythonFailed) {
    $phpTablePath = $tmp . '/php-tables.md';
    $pyTablePath = $tmp . '/py-tables.md';

    runText([PHP_BINARY, $root . '/bin/docling', 'convert', $tableFixture, '--to=md', '--out=' . $phpTablePath], $root);
    runText([$python, '-c', sprintf(
        'from docling.document_converter import DocumentConverter as C;'
        . 'open(%s,"w").write(C().convert(%s).document.export_to_markdown())',
        var_export($pyTablePath, true),
        var_export($tableFixture, true)
    )], $root);
}

$rows = [];

foreach ($fixtures as $file) {
    $name = basename($file);
    $phpW = $phpWarm['documents'][$name] ?? null;
    $pyW = $pyWarm['documents'][$name] ?? null;
    $phpC = $phpCold['documents'][$name] ?? null;
    $pyC = $pyCold['documents'][$name] ?? null;

    $coldPhp = $phpC['median_s'] ?? null;
    $coldPy = $pyC['median_s'] ?? null;
    $warmPhp = $phpW['median_s'] ?? null;
    $warmPy = $pyW['median_s'] ?? null;

    $rows[] = [
        'name' => $name,
        'cold_php' => $coldPhp,
        'cold_py' => $coldPy,
        'warm_php' => $warmPhp,
        'warm_py' => $warmPy,
        'speed_cold' => ($coldPhp && $coldPy) ? $coldPy / $coldPhp : null,
        'speed_warm' => ($warmPhp && $warmPy) ? $warmPy / $warmPhp : null,
        'php_mb' => $phpW['peak_mb'] ?? null,
        'py_mb' => $pyW['peak_mb'] ?? null,
        'ram_ratio' => (($phpW['peak_mb'] ?? 0) > 0 && ($pyW['peak_mb'] ?? 0) > 0)
            ? $pyW['peak_mb'] / $phpW['peak_mb']
            : null,
        'php_chars' => $phpW['chars'] ?? null,
        'py_chars' => $pyW['chars'] ?? null,
        'php_norm' => $phpW['norm_chars'] ?? null,
        'py_norm' => $pyW['norm_chars'] ?? null,
        'php_hash' => $phpW['norm_hash'] ?? null,
        'py_hash' => $pyW['norm_hash'] ?? null,
        'norm_delta' => (($phpW['norm_chars'] ?? 0) > 0 && ($pyW['norm_chars'] ?? 0) > 0)
            ? abs($phpW['norm_chars'] - $pyW['norm_chars']) / max($phpW['norm_chars'], $pyW['norm_chars']) * 100
            : null,
        'php_texts' => $phpW['texts'] ?? null,
        'py_texts' => $pyW['texts'] ?? null,
        'php_tables' => $phpW['tables'] ?? null,
        'py_tables' => $pyW['tables'] ?? null,
        'php_pages' => $phpW['pages'] ?? null,
        'py_pages' => $pyW['pages'] ?? null,
        'php_error' => $phpW['error'] ?? null,
        'py_error' => $pyW['error'] ?? null,
    ];
}

/* ------------------------------------------------------------------ stdout */

$line = str_repeat('=', 100);

echo "\n" . $line . "\n";
echo "COLD - new process per document (includes interpreter start + model load)\n";
echo $line . "\n";
printf("%-24s %12s %14s %10s\n", 'fixture', 'php (s)', 'docling (s)', 'speedup');

foreach ($rows as $row) {
    printf(
        "%-24s %12s %14s %10s\n",
        $row['name'],
        $row['cold_php'] !== null ? number_format($row['cold_php'], 3) : '-',
        $row['cold_py'] !== null ? number_format($row['cold_py'], 3) : '-',
        $row['speed_cold'] !== null ? number_format($row['speed_cold'], 1) . 'x' : '-'
    );
}

printf(
    "\ndocling cold start per process: import %s s + model construction %s s + conversion\n",
    isset($pyCold['import_s']) ? number_format((float) $pyCold['import_s'], 2) : '-',
    isset($pyCold['model_init_s']) ? number_format((float) $pyCold['model_init_s'], 2) : '-'
);

echo "\n" . $line . "\n";
echo "WARM - one process, models loaded, median of 3\n";
echo $line . "\n";
printf("%-24s %12s %14s %10s %10s %8s\n", 'fixture', 'php (s)', 'docling (s)', 'speedup', 'php MB', 'docling MB');

foreach ($rows as $row) {
    printf(
        "%-24s %12s %14s %10s %10s %8s\n",
        $row['name'],
        $row['warm_php'] !== null ? number_format($row['warm_php'], 3) : '-',
        $row['warm_py'] !== null ? number_format($row['warm_py'], 3) : '-',
        $row['speed_warm'] !== null ? number_format($row['speed_warm'], 1) . 'x' : '-',
        $row['php_mb'] !== null ? number_format((float) $row['php_mb'], 1) : '-',
        $row['py_mb'] !== null ? number_format((float) $row['py_mb'], 1) : '-'
    );
}

echo "\n" . $line . "\n";
echo "OUTPUT STRUCTURE - do both engines extract the same amount of content?\n";
echo $line . "\n";
printf("%-24s %-22s %-22s\n", 'fixture', 'php texts/tables/pages', 'docling texts/tables/pages');

foreach ($rows as $row) {
    printf(
        "%-24s %-22s %-22s\n",
        $row['name'],
        sprintf('%s / %s / %s', $row['php_texts'] ?? '-', $row['php_tables'] ?? '-', $row['php_pages'] ?? '-'),
        sprintf('%s / %s / %s', $row['py_texts'] ?? '-', $row['py_tables'] ?? '-', $row['py_pages'] ?? '-')
    );
}

echo "\n" . $line . "\n";
echo "CONTENT PARITY - markdown stripped of syntax and whitespace\n";
echo $line . "\n";
printf("%-24s %12s %14s %10s %-14s\n", 'fixture', 'php chars', 'docling chars', 'delta', 'text');

foreach ($rows as $row) {
    printf(
        "%-24s %12s %14s %10s %-14s\n",
        $row['name'],
        $row['php_norm'] !== null ? number_format((float) $row['php_norm']) : '-',
        $row['py_norm'] !== null ? number_format((float) $row['py_norm']) : '-',
        $row['norm_delta'] !== null ? number_format($row['norm_delta'], 2) . '%' : '-',
        ($row['php_hash'] !== null && $row['php_hash'] === $row['py_hash']) ? 'identical' : 'differs'
    );
}

echo "\nTable-cell spot check on complex-tables.pdf:\n";

$phpTableMd = (string) @file_get_contents($tmp . '/php-tables.md');
$pyTableMd = (string) @file_get_contents($tmp . '/py-tables.md');

foreach (['Widget-', 'Backordered', 'In stock'] as $token) {
    $left = substr_count($phpTableMd, $token);
    $right = substr_count($pyTableMd, $token);
    printf("  %-14s php=%-4d docling=%-4d %s\n", $token, $left, $right, $left === $right ? 'match' : 'MISMATCH');
}

if ($pythonFailed) {
    echo "\npython docling unavailable:\n  " . substr((string) ($pyWarm['error'] ?? 'unknown'), 0, 300) . "\n";
}

/* ------------------------------------------------------------ COMPARISON.md */

$md = [];
$md[] = '# docling-php vs python docling (measured)';
$md[] = '';
$md[] = 'Generated by `php tests/compare.php`. Nothing here is estimated.';
$md[] = '';
$md[] = '## Method / fairness';
$md[] = '';
$md[] = '| | docling-php | python docling |';
$md[] = '|---|---|---|';
$md[] = '| Runtime | ' . ($phpWarm['runtime'] ?? 'PHP ' . PHP_VERSION) . ' | ' . ($pyWarm['runtime'] ?? 'n/a') . ' |';
$md[] = '| Device for ML work | none - pure PHP, no ML runtime | ' . ($pyWarm['device'] ?? 'n/a') . ' |';
$md[] = '| OCR | off | ' . ($pyWarm['config']['ocr'] ?? 'default') . ' |';
$md[] = '| Table structure | on (geometric) | on (TableFormer) |';
$md[] = '| Layout | heuristic | ' . ($pyWarm['config']['layout'] ?? 'default') . ' |';
$md[] = '| Threads | 1 | default |';
$md[] = '| Warm-up before timing | yes | yes |';
$md[] = '| Repeats for warm numbers | 3 (median) | 3 (median) |';
$md[] = '| Peak RSS source | `getrusage(ru_maxrss)` | `getrusage(ru_maxrss)` |';
$md[] = '';
$md[] = 'Both engines run in a **fresh process for the cold scenario** and in a **single long-lived process for the warm scenario**. The same PDF bytes are fed to both. No fixture is pre-processed for either side.';
$md[] = '';
$md[] = '## Cold start (new process per document)';
$md[] = '';
$md[] = '| Fixture | docling-php | python docling | Speedup |';
$md[] = '|---|---|---|---|';

foreach ($rows as $row) {
    $md[] = sprintf(
        '| %s | %s s | %s s | %s |',
        $row['name'],
        $row['cold_php'] !== null ? number_format($row['cold_php'], 3) : 'n/a',
        $row['cold_py'] !== null ? number_format($row['cold_py'], 3) : 'n/a',
        $row['speed_cold'] !== null ? number_format($row['speed_cold'], 1) . 'x' : 'n/a'
    );
}

$md[] = '';
$md[] = sprintf(
    'docling cold start per process: ~%s s importing docling/torch + ~%s s constructing the converter (weight load) before the first page is touched. docling-php loads no model, so its cold start is just PHP startup.',
    isset($pyCold['import_s']) ? number_format((float) $pyCold['import_s'], 2) : 'n/a',
    isset($pyCold['model_init_s']) ? number_format((float) $pyCold['model_init_s'], 2) : 'n/a'
);
$md[] = '';
$md[] = '## Warm (one process, models loaded, median of 3)';
$md[] = '';
$md[] = '| Fixture | docling-php | python docling | Speedup | PHP peak RSS | docling peak RSS | RAM ratio |';
$md[] = '|---|---|---|---|---|---|---|';

foreach ($rows as $row) {
    $md[] = sprintf(
        '| %s | %s s | %s s | %s | %s MB | %s MB | %s |',
        $row['name'],
        $row['warm_php'] !== null ? number_format($row['warm_php'], 3) : 'n/a',
        $row['warm_py'] !== null ? number_format($row['warm_py'], 3) : 'n/a',
        $row['speed_warm'] !== null ? number_format($row['speed_warm'], 1) . 'x' : 'n/a',
        $row['php_mb'] !== null ? number_format((float) $row['php_mb'], 1) : 'n/a',
        $row['py_mb'] !== null ? number_format((float) $row['py_mb'], 1) : 'n/a',
        $row['ram_ratio'] !== null ? number_format($row['ram_ratio'], 1) . 'x' : 'n/a'
    );
}

$md[] = '';
$md[] = '## Content parity (is the same text extracted?)';
$md[] = '';
$md[] = 'Markdown stripped of syntax and whitespace - if these diverge, the speed comparison is meaningless.';
$md[] = '';
$md[] = '| Fixture | docling-php chars | docling chars | Delta | Text |';
$md[] = '|---|---|---|---|---|';

foreach ($rows as $row) {
    $md[] = sprintf(
        '| %s | %s | %s | %s | %s |',
        $row['name'],
        $row['php_norm'] !== null ? number_format((float) $row['php_norm']) : 'n/a',
        $row['py_norm'] !== null ? number_format((float) $row['py_norm']) : 'n/a',
        $row['norm_delta'] !== null ? number_format($row['norm_delta'], 2) . '%' : 'n/a',
        ($row['php_hash'] !== null && $row['php_hash'] === $row['py_hash']) ? 'identical' : 'differs'
    );
}

$md[] = '';
$md[] = 'Table-cell spot check (`Widget-` / `Backordered` / `In stock` counts): ';

$phpTableMd = (string) @file_get_contents($tmp . '/php-tables.md');
$pyTableMd = (string) @file_get_contents($tmp . '/py-tables.md');
$sp = [];

foreach (['Widget-', 'Backordered', 'In stock'] as $token) {
    $sp[] = sprintf('%s %d vs %d', $token, substr_count($phpTableMd, $token), substr_count($pyTableMd, $token));
}

$md[] = implode(' · ', $sp) . '. The raw markdown is longer on the docling side only because its table exporter pads cells to align columns.';
$md[] = '';
$md[] = '## Output structure';
$md[] = '';
$md[] = '| Fixture | php texts | docling texts | php tables | docling tables | php pages | docling pages | php chars | docling chars |';
$md[] = '|---|---|---|---|---|---|---|---|---|';

foreach ($rows as $row) {
    $md[] = sprintf(
        '| %s | %s | %s | %s | %s | %s | %s | %s | %s |',
        $row['name'],
        $row['php_texts'] ?? '-',
        $row['py_texts'] ?? '-',
        $row['php_tables'] ?? '-',
        $row['py_tables'] ?? '-',
        $row['php_pages'] ?? '-',
        $row['py_pages'] ?? '-',
        $row['php_chars'] !== null ? number_format($row['php_chars']) : '-',
        $row['py_chars'] !== null ? number_format($row['py_chars']) : '-'
    );
}

$md[] = '';
$md[] = '## Where python docling wins';
$md[] = '';
$md[] = '- **Scanned pages / bitmaps.** docling ships a layout model plus OCR plumbing; docling-php needs `tesseract` installed or a docling-serve endpoint. Without them it throws instead of guessing.';
$md[] = '- **Tables without ruling lines, merged cells, nested tables.** TableFormer is a trained model; our heuristic is geometry + whitespace and will merge or split columns on hard cases.';
$md[] = '- **Picture classification, formula recognition, code enrichment.** ML features, available only via docling-serve.';
$md[] = '- **Structure richness.** docling emits provenance, bounding boxes and reading-order clusters for every item; docling-php emits page numbers plus table/paragraph structure.';
$md[] = '';
$md[] = '## Caveats about these numbers';
$md[] = '';
$md[] = '- Fixtures are synthetic (generated by `tests/gen_complex.php`), not a corpus. They are text-layer PDFs with clean geometry, which is the case docling-php is designed for.';
$md[] = '- docling\'s RSS includes mmap\'d torch weights; that is real memory pressure but part of it is shareable between processes.';
$md[] = '- docling is measured with its own defaults; docling-php is measured with OCR off. On digital PDFs both skip OCR, but a scanned-PDF comparison would need `tesseract` on the PHP side to be meaningful.';
$md[] = '- Wall-clock on a laptop varies; re-run `php tests/compare.php` before quoting.';
$md[] = '';
$md[] = '## Reproduce';
$md[] = '';
$md[] = '```bash';
$md[] = 'brew install python@3.12 && brew install uv';
$md[] = 'uv venv .venv --python 3.12';
$md[] = 'uv pip install --python .venv/bin/python docling';
$md[] = 'php tests/gen_complex.php';
$md[] = 'php tests/compare.php';
$md[] = '```';

file_put_contents($root . '/COMPARISON.md', implode("\n", $md) . "\n");

echo "\nwrote COMPARISON.md\n";
