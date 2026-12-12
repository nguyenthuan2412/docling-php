<?php

declare(strict_types=1);

/**
 * Zero-dependency smoke test. Run with: php tests/smoke.php
 *
 * Generates its own fixtures (docx zip, hand-built PDF, html, md, csv, txt)
 * so it works offline and without composer install.
 */

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($vendorAutoload)) {
    require $vendorAutoload;
}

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

$tmp = __DIR__ . '/tmp';

if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}

$failures = 0;
$rows = [];

function check(bool $condition, string $message): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "  ✗ {$message}\n";
    }
}

/**
 * Minimal, spec-valid DOCX container.
 */
function fixtureDocx(string $path): void
{
    $contentTypes = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>
XML;

    $rels = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>
XML;

    $document = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>
<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Bao cao tai chinh 2025</w:t></w:r></w:p>
<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Phan 1: Tong quan</w:t></w:r></w:p>
<w:p><w:r><w:t>Day la doan van ban dau tien cua tai lieu mau.</w:t></w:r></w:p>
<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Muc thu nhat</w:t></w:r></w:p>
<w:tbl>
<w:tr><w:tc><w:p><w:r><w:t>Nam</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Doanh thu</w:t></w:r></w:p></w:tc></w:tr>
<w:tr><w:tc><w:p><w:r><w:t>2024</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>1.2M</w:t></w:r></w:p></w:tc></w:tr>
<w:tr><w:tc><w:p><w:r><w:t>2025</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>1.9M</w:t></w:r></w:p></w:tc></w:tr>
</w:tbl>
<w:p><w:r><w:t>Ket luan cuoi tai lieu.</w:t></w:r></w:p>
</w:body></w:document>
XML;

    @unlink($path);
    $zip = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Cannot create docx fixture.');
    }

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('word/document.xml', $document);
    $zip->close();
}

/**
 * Minimal, spec-valid 2-page PDF.
 *
 * @param list<list<array{0:int,1:string}>> $pages
 */
function fixturePdf(string $path, array $pages): void
{
    $kids = [];
    $objects = [];
    $next = 4;

    foreach ($pages as $texts) {
        $pageObject = $next++;
        $contentObject = $next++;
        $kids[] = $pageObject . ' 0 R';

        $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
            . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentObject . ' 0 R >>';

        $content = '';
        $y = 720;

        foreach ($texts as [$size, $text]) {
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
            $content .= sprintf("BT /F1 %d Tf 72 %d Td (%s) Tj ET\n", $size, $y, $escaped);
            $y -= $size + 18;
        }

        $objects[$contentObject] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
    }

    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids [ ' . implode(' ', $kids) . ' ] /Count ' . count($pages) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [];

    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
    }

    $startxref = strlen($pdf);
    $size = max(array_keys($objects)) + 1;
    $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";

    for ($index = 1; $index < $size; $index++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$index] ?? 0);
    }

    $pdf .= 'trailer' . "\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $startxref . "\n%%EOF\n";

    file_put_contents($path, $pdf);
}

$docx = $tmp . '/sample.docx';
$pdf = $tmp . '/sample.pdf';
$html = $tmp . '/sample.html';
$md = $tmp . '/sample.md';
$csv = $tmp . '/sample.csv';
$txt = $tmp . '/sample.txt';

fixtureDocx($docx);

fixturePdf($pdf, [
    [
        [24, 'Annual Financial Report'],
        [14, 'Section 1 Introduction'],
        [11, 'Annual Financial Report   Section 1 Introduction'],
        [11, 'This paragraph belongs to the first page of the document.'],
    ],
    [
        [14, 'Section 2 Results'],
        [11, 'Revenue grew significantly during the year under review.'],
        [11, 'Costs remained flat across all business units.'],
    ],
]);

file_put_contents($html, <<<'HTML'
<!doctype html><html><body>
<h1>Product Manual</h1>
<p>Intro paragraph with <b>bold</b> text.</p>
<ul><li>First bullet</li><li>Second bullet</li></ul>
<h2>Specifications</h2>
<table><tr><th>Model</th><th>Weight</th></tr><tr><td>A1</td><td>1.2kg</td></tr></table>
<img src="diagram.png" alt="Wiring diagram">
</body></html>
HTML);

file_put_contents($md, <<<'MD'
# Release Notes

Some intro text with **emphasis**.

## Changes

| Version | Change |
|---------|--------|
| 1.0     | Initial |

- fixed parser
- faster layout

```php
echo "hello";
```
MD);

file_put_contents($csv, "name,role,score\nAlice,Engineer,9\nBob,Designer,7\n");
file_put_contents($txt, "QUARTERLY REPORT\n\nThe quarter performed well across all regions.\n\n1. Revenue\n\nRevenue increased by ten percent.\n");

$adoc = $tmp . '/sample.adoc';
$vtt = $tmp . '/sample.vtt';
$jats = $tmp . '/sample-jats.xml';

file_put_contents($adoc, <<<'ADOC'
= AsciiDoc Guide

Intro paragraph of the guide.

== Data

|===
|Name|Role
|Alice|Engineer
|Bob|Designer
|===

* first bullet
* second bullet

NOTE: remember this caveat.
ADOC);

file_put_contents($vtt, <<<'VTT'
WEBVTT

00:00:01.000 --> 00:00:04.000
Hello and welcome to the show.

00:00:05.000 --> 00:00:08.000
Today we discuss <v Speaker>document parsing pipelines.
VTT);

file_put_contents($jats, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<article><front><article-meta><title-group><article-title>Deep Parsing of Tables</article-title></title-group></article-meta></front>
<body>
<sec><title>Introduction</title><p>Tables are hard.</p>
<sec><title>Prior work</title><p>Many models exist.</p></sec>
</sec>
<table-wrap><table><tr><th>Model</th><th>F1</th></tr><tr><td>TableFormer</td><td>0.93</td></tr></table></table-wrap>
</body></article>
XML);

$inputs = [
    'docx' => $docx,
    'pdf' => $pdf,
    'html' => $html,
    'md' => $md,
    'csv' => $csv,
    'txt' => $txt,
    'adoc' => $adoc,
    'vtt' => $vtt,
    'jats' => $jats,
];

$converter = Converter::make(ConvertOptions::make()->withOcr(false));

echo "docling-php smoke test\n";
echo str_repeat('-', 78) . "\n";
printf("%-6s %-8s %8s %8s %10s  %s\n", 'fmt', 'status', 'blocks', 'tables', 'ms', 'peak');

foreach ($inputs as $format => $file) {
    $started = microtime(true);

    try {
        $document = $converter->convert($file);
    } catch (Throwable $exception) {
        echo "  ✗ {$format}: " . $exception->getMessage() . "\n";
        $failures++;
        continue;
    }

    $elapsed = (microtime(true) - $started) * 1000;
    $texts = count($document->texts());
    $tables = count($document->tables());

    check($document->charCount() > 20 || $tables > 0, "{$format}: expected content");
    check($texts + $tables > 0, "{$format}: expected at least one block");

    if ($format === 'docx') {
        check($tables === 1, 'docx: expected exactly one table');
        check(isset($document->texts()[1]) && $document->texts()[1]->level === 1, 'docx: Heading1 -> level 1');
        check(in_array('title', array_map(static fn ($i) => $i->label, $document->texts()), true), 'docx: title label');
        check(str_contains($document->markdown(), '| Nam |'), 'docx: markdown table header');
    }

    if ($format === 'pdf') {
        check($document->pageCount() >= 2, 'pdf: expected 2 pages');
    }

    if ($format === 'html') {
        check(count($document->pictures()) === 1, 'html: expected one image');
        check($tables === 1, 'html: expected one table');
    }

    if ($format === 'md') {
        check($tables === 1, 'md: expected one table');
        check(in_array('code', array_map(static fn ($i) => $i->label, $document->texts()), true), 'md: code block');
    }

    if ($format === 'csv') {
        check($tables === 1, 'csv: expected one table');
        check(count($document->tables()[0]->toRecords()) === 2, 'csv: expected two data records');
    }

    if ($format === 'adoc') {
        check($tables === 1, 'adoc: expected one table');
        check(in_array('title', array_map(static fn ($i) => $i->label, $document->texts()), true), 'adoc: document title');
        check(in_array('list_item', array_map(static fn ($i) => $i->label, $document->texts()), true), 'adoc: list items');
    }

    if ($format === 'vtt') {
        check($texts >= 2, 'vtt: expected at least two cues');
    }

    if ($format === 'jats') {
        check($tables === 1, 'jats: expected one table');
        check(count($document->texts()) >= 4, 'jats: expected article title + sections + paragraph');
    }

    printf(
        "%-6s %-8s %8d %8d %10.1f  %.1f MB\n",
        $format,
        'ok',
        $texts + $tables,
        $tables,
        $elapsed,
        memory_get_peak_usage(true) / 1048576
    );
}

echo str_repeat('-', 78) . "\n";

// JSON round-trip
$document = $converter->convert($docx);
$json = $document->toJson();
$restored = \DoclingPhp\DoclingDocument::fromArray(json_decode($json, true));

check($restored->markdown() === $document->markdown(), 'json: round-trip markdown equality');
check(count($restored->texts()) === count($document->texts()), 'json: round-trip text count');

$jsonPath = $tmp . '/sample.json';
$document->saveJson($jsonPath);
check(is_file($jsonPath) && json_decode((string) file_get_contents($jsonPath), true) !== null, 'json: streaming writer produces valid json');

$mdPath = $tmp . '/sample.out.md';
$document->saveMarkdown($mdPath);
check(is_file($mdPath) && filesize($mdPath) > 0, 'md: writer');

echo $failures === 0 ? "ALL CHECKS PASSED\n" : "{$failures} CHECK(S) FAILED\n";

exit($failures === 0 ? 0 : 1);
