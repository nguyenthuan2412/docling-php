<?php

declare(strict_types=1);

/**
 * Runs inside the clean room image. Converts every fixture and prints a
 * matrix: what works with nothing but `composer require`.
 */

require '/app/vendor/autoload.php';

use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;

$binaries = ['pdftohtml', 'pdftotext', 'tesseract', 'antiword', 'catdoc'];
$present = [];

foreach ($binaries as $binary) {
    $path = trim((string) @shell_exec('command -v ' . $binary . ' 2>/dev/null'));
    $present[$binary] = $path !== '' ? $path : '-';
}

printf(
    "PHP %s | ext-zip=%s ext-dom=%s ext-xmlreader=%s ext-gd=%s\n",
    PHP_VERSION,
    extension_loaded('zip') ? 'yes' : 'NO',
    extension_loaded('dom') ? 'yes' : 'NO',
    class_exists(XMLReader::class) ? 'yes' : 'NO',
    extension_loaded('gd') ? 'yes' : 'NO'
);

printf("external binaries: %s\n\n", implode('  ', array_map(
    static fn (string $name, string $path): string => $name . '=' . $path,
    array_keys($present),
    array_values($present)
)));

$extensions = ['pdf', 'docx', 'pptx', 'xlsx', 'html', 'md', 'adoc', 'vtt', 'xml', 'csv', 'txt', 'png', 'jpg', 'mp3'];

$files = array_values(array_filter(
    glob('/pkg/tests/tmp/*') ?: [],
    static fn (string $file): bool => in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), $extensions, true)
));

sort($files);

$converter = Converter::make(ConvertOptions::make()->withOcr(false));

printf("%-30s %-6s %6s %6s %7s %8s %10s  %s\n", 'fixture', 'status', 'pages', 'texts', 'tables', 'chars', 'ms', 'note');
echo str_repeat('-', 116) . "\n";

$failures = 0;

// Fixtures that legitimately need OCR; CI passes them via ALLOW_FAILURES so the
// job fails only on real regressions.
$allowed = array_filter(array_map(
    'trim',
    explode(',', (string) (getenv('ALLOW_FAILURES') ?: ''))
));

foreach ($files as $file) {
    $started = microtime(true);

    try {
        $document = $converter->convert($file);
        $status = 'ok';
        $note = '';
        $pages = $document->pageCount();
        $texts = count($document->texts());
        $tables = count($document->tables());
        $chars = $document->charCount();
    } catch (Throwable $exception) {
        $pages = $texts = $tables = $chars = 0;

        if (in_array(basename($file), $allowed, true)) {
            $status = 'skip';
            $note = 'expected (needs tesseract)';
        } else {
            $status = 'FAIL';
            $note = substr($exception->getMessage(), 0, 46);
            $failures++;
        }
    }

    printf(
        "%-30s %-6s %6s %6s %7s %8s %10.1f  %s\n",
        basename($file),
        $status,
        $pages ?: '-',
        $texts ?: '-',
        $tables ?: '-',
        $chars ?: '-',
        (microtime(true) - $started) * 1000,
        $note
    );
}

echo str_repeat('-', 116) . "\n";
printf("%d fixture(s), %d failure(s)\n", count($files), $failures);

if ($allowed !== []) {
    printf("allowed to fail (OCR only): %s\n", implode(', ', $allowed));
}

exit($failures === 0 ? 0 : 1);
