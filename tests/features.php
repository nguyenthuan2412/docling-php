<?php

declare(strict_types=1);

/**
 * Extended feature + edge-case suite. Run with: php tests/features.php
 *
 * Zero-dependency: builds documents programmatically and generates its own
 * fixtures, so it runs offline. Covers the pieces added on top of smoke.php:
 *   - HTML / DocTags / Markdown / plain-text / JSON export
 *   - provenance (bbox + charspan) and per-item confidence round-trip
 *   - the RAG chunker (headings, size budget, overlap, unicode, tables, pictures)
 *   - language detection across scripts and Latin languages
 *   - layout bounding boxes
 *   - format conversion (HTML, Markdown, CSV, DOCX)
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
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TableItem;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Layout\LayoutAnalyzer;
use DoclingPhp\Layout\Line;
use DoclingPhp\Support\Chunker;
use DoclingPhp\Support\LanguageDetector;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Process;
use DoclingPhp\Support\Zip;

$tmp = __DIR__ . '/tmp/features';

if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}

$failures = 0;
$checks = 0;

function check(bool $condition, string $message): void
{
    global $failures, $checks;
    $checks++;

    if (!$condition) {
        $failures++;
        echo "  ✗ {$message}\n";
    }
}

function section(string $title): void
{
    echo "\n### {$title}\n";
}

/**
 * Expected HTML-escaped form, built at runtime so the source file never
 * contains entity literals that a toolchain might normalise.
 */
function ent(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * DocTags escapes only & < > (no quotes).
 */
function entTags(string $value): string
{
    return str_replace(['&', '<', '>'], ['&' . 'amp;', '&' . 'lt;', '&' . 'gt;'], $value);
}

function buildDoc(): DoclingDocument
{
    $doc = new DoclingDocument('sample.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

    $doc->addText('The Title', TextItem::LABEL_TITLE, 1, 1, [[
        'page_no' => 1,
        'bbox' => ['l' => 10, 't' => 20, 'r' => 400, 'b' => 40, 'coord_origin' => 'TOPLEFT'],
        'charspan' => [0, 9],
    ]]);
    $doc->addText('Intro', TextItem::LABEL_SECTION, 1, 1);
    $doc->addText('First paragraph with <script>alert("x")</script> & symbols.', TextItem::LABEL_PARAGRAPH, 0, 1);
    $doc->addText('item one', TextItem::LABEL_LIST, 0, 1);
    $doc->addText('item two', TextItem::LABEL_LIST, 0, 1);
    $doc->addText('function f() { return 1; }', TextItem::LABEL_CODE, 0, 2);
    $doc->addText('E = mc^2', TextItem::LABEL_FORMULA, 0, 2);
    $doc->addText('A caption', TextItem::LABEL_CAPTION, 0, 2);
    $doc->addText('Footnote text', TextItem::LABEL_FOOTNOTE, 0, 2);
    $doc->addText('Ref [1]', TextItem::LABEL_REFERENCE, 0, 2);
    $doc->addText('confident text', TextItem::LABEL_PARAGRAPH, 0, 2, [], 88.5);
    $doc->addTable(
        [[['t' => 'a'], ['t' => 'b']], [['t' => '1'], ['t' => '2']]],
        ['Cap'],
        2,
        [['page_no' => 2, 'bbox' => ['l' => 5, 't' => 5, 'r' => 50, 'b' => 50, 'coord_origin' => 'TOPLEFT']]]
    );
    $doc->addPicture('img.png', ['A cat'], 2);

    return $doc;
}

function makeDocx(string $path): void
{
    if (!class_exists('ZipArchive')) {
        return;
    }

    @unlink($path);
    $zip = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE) !== true) {
        return;
    }

    $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        . '<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Docx Title</w:t></w:r></w:p>'
        . '<w:p><w:r><w:t>Docx paragraph body.</w:t></w:r></w:p>'
        . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>H1</w:t></w:r></w:p></w:tc>'
        . '<w:tc><w:p><w:r><w:t>H2</w:t></w:r></w:p></w:tc></w:tr>'
        . '<w:tr><w:tc><w:p><w:r><w:t>v1</w:t></w:r></w:p></w:tc>'
        . '<w:tc><w:p><w:r><w:t>v2</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
        . '</w:body></w:document>';

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/document.xml', $document);
    $zip->close();
}

/**
 * Minimal, spec-valid multi-page PDF.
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

/**
 * @param array<string,string> $entries
 */
function zipFile(string $path, array $entries): void
{
    if (!class_exists('ZipArchive')) {
        return;
    }

    @unlink($path);
    $zip = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return;
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
}

echo "docling-php feature & edge-case suite\n";
echo str_repeat('-', 78) . "\n";

$doc = buildDoc();

// ---------------------------------------------------------------------------
section('HTML export');

$html = $doc->toHtml();

check(str_starts_with($html, '<!DOCTYPE html>'), 'html: starts with doctype');
check(str_contains($html, 'lang="und"'), 'html: has lang attribute');
check(str_contains($html, '<title>sample.docx</title>'), 'html: document title');
check(str_contains($html, '<h1>The Title</h1>'), 'html: title -> h1');
check(str_contains($html, '<h2>Intro</h2>'), 'html: section -> h2');
check(str_contains($html, '<ul><li>item one</li><li>item two</li></ul>'), 'html: consecutive lists grouped');
check(str_contains($html, '<table>') && str_contains($html, '<th>a</th>'), 'html: table + thead');
check(str_contains($html, '<td>1</td>'), 'html: table body cell');
check(str_contains($html, '<figcaption>Cap</figcaption>'), 'html: table caption');
check(str_contains($html, '<pre><code>'), 'html: code block');
check(str_contains($html, '<div class="formula">'), 'html: formula');
check(str_contains($html, '<p class="caption">A caption</p>'), 'html: caption');
check(str_contains($html, '<p class="footnote">Footnote text</p>'), 'html: footnote');
check(str_contains($html, '<p class="reference">Ref [1]</p>'), 'html: reference');
check(str_contains($html, '<img src="img.png" alt="A cat">'), 'html: image');
check(str_contains($html, ent('<script>')), 'html: escapes tags');
check(!str_contains($html, '<script>alert'), 'html: no raw script tag');

// ---------------------------------------------------------------------------
section('Markdown / plain text');

$md = $doc->markdown();

check(str_contains($md, '# The Title'), 'md: title heading');
check(str_contains($md, '## Intro'), 'md: section heading');
check(str_contains($md, '- item one'), 'md: list item');
check(str_contains($md, '```'), 'md: code fence');
check(str_contains($md, '$$'), 'md: formula fence');
check(str_contains($md, '| a | b |'), 'md: table header row');
check(str_contains($md, '<!-- image -->'), 'md: image placeholder like docling');

$paddedTable = new DoclingDocument('padded');
$paddedTable->addTable([[['t' => 'a'], ['t' => 'longer']], [['t' => 'xx'], ['t' => 'y']]]);
$paddedLines = explode("\n", $paddedTable->markdown());
check(mb_strlen($paddedLines[0]) === mb_strlen($paddedLines[1]), 'md: table rows padded to equal width');
check(preg_match('/^\|[-|]+\|$/', $paddedLines[1]) === 1, 'md: table separator uses docling dashes');

$listRun = new DoclingDocument('list-run');
$listRun->addText('one', TextItem::LABEL_LIST);
$listRun->addText('two', TextItem::LABEL_LIST);
check($listRun->markdown() === "- one\n- two", 'md: consecutive list items stay on consecutive lines');

$numberedRun = new DoclingDocument('numbered');
$numberedRun->addText('1. first', TextItem::LABEL_LIST);
$numberedRun->addText('2. second', TextItem::LABEL_LIST);
check($numberedRun->markdown() === "1. first\n2. second", 'md: enumerated list keeps its marker');

$plain = $doc->plainText();
check(str_contains($plain, 'The Title'), 'txt: contains title');
check(str_contains($plain, 'a | b'), 'txt: flattened table');

$paraText = new DoclingDocument('p');
$paraText->addText('first paragraph', TextItem::LABEL_PARAGRAPH);
$paraText->addText('second paragraph', TextItem::LABEL_PARAGRAPH);
check($paraText->plainText() === "first paragraph\n\nsecond paragraph", 'txt: blank line between paragraphs');

$paraTable = new DoclingDocument('t');
$paraTable->addTable([[['t' => 'r1c1'], ['t' => 'r1c2']], [['t' => 'r2c1'], ['t' => 'r2c2']]]);
check($paraTable->plainText() === "r1c1 | r1c2\nr2c1 | r2c2", 'txt: single newline between table rows');

// ---------------------------------------------------------------------------
section('DocTags export');

$tags = $doc->toDocTags();

check(str_contains($tags, '<title>The Title</title>'), 'tags: title');
check(str_contains($tags, '<section_header>Intro</section_header>'), 'tags: section');
check(str_contains($tags, '<text>First paragraph'), 'tags: text');
check(str_contains($tags, '<list>item one</list>'), 'tags: list');
check(str_contains($tags, '<table><row><cell>a</cell><cell>b</cell></row>'), 'tags: table');
check(str_contains($tags, '<picture><caption>A cat</caption><uri>img.png</uri></picture>'), 'tags: picture');
check(str_contains($tags, '<loc_10><loc_20><loc_400><loc_40><title>'), 'tags: location tokens from bbox');
check(str_contains($tags, entTags('<script>')), 'tags: escapes tags');

// ---------------------------------------------------------------------------
section('JSON structure + round-trip');

$array = $doc->toArray();

check(isset($array['texts'][0]['prov'][0]['bbox']), 'json: bbox on first text');
check(($array['texts'][0]['prov'][0]['charspan'] ?? null) === [0, 9], 'json: charspan');

$confidence = null;

foreach ($array['texts'] as $text) {
    if (($text['text'] ?? '') === 'confident text') {
        $confidence = $text['confidence'] ?? null;
    }
}

check($confidence === 88.5, 'json: per-item confidence');
check(isset($array['tables'][0]['prov'][0]['bbox']), 'json: bbox on table');

$restored = DoclingDocument::fromArray($array)->toArray();
check(json_encode($array['texts']) === json_encode($restored['texts']), 'roundtrip: texts identical');
check(json_encode($array['tables']) === json_encode($restored['tables']), 'roundtrip: tables identical');
check(json_encode($array['pictures']) === json_encode($restored['pictures']), 'roundtrip: pictures identical');
check(str_contains(json_encode($restored, JSON_UNESCAPED_UNICODE), '"confidence":88.5'), 'roundtrip: confidence kept');

// ---------------------------------------------------------------------------
section('Chunker: structure');

$empty = new DoclingDocument('empty');
check($empty->chunks() === [], 'chunk: empty document -> no chunks');

$single = new DoclingDocument('single');
$single->addText('just one short paragraph', TextItem::LABEL_PARAGRAPH, 0, 1, [], null);
$singleChunks = $single->chunks(100, 0);
check(count($singleChunks) === 1, 'chunk: single paragraph -> 1 chunk');
check($singleChunks[0]['text'] === 'just one short paragraph', 'chunk: text preserved');
check($singleChunks[0]['page'] === 1, 'chunk: page recorded');

$sectioned = new DoclingDocument('sectioned');
$sectioned->addText('Doc', TextItem::LABEL_TITLE, 1);
$sectioned->addText('Sec A', TextItem::LABEL_SECTION, 1);
$sectioned->addText('alpha', TextItem::LABEL_PARAGRAPH, 0, 1);
$sectioned->addText('beta', TextItem::LABEL_PARAGRAPH, 0, 1);
$sectioned->addText('Sec B', TextItem::LABEL_SECTION, 1);
$sectioned->addText('gamma', TextItem::LABEL_PARAGRAPH, 0, 2);

$sectionChunks = $sectioned->chunks(500, 0);
check(count($sectionChunks) === 2, 'chunk: heading change flushes (' . count($sectionChunks) . ')');
check($sectionChunks[0]['headings'] === ['Sec A'], 'chunk: first headings = Sec A');
check(str_starts_with($sectionChunks[0]['text'], 'Sec A'), 'chunk: first text prefixed with heading path');
check(str_contains($sectionChunks[0]['text'], 'alpha') && str_contains($sectionChunks[0]['text'], 'beta'), 'chunk: first body complete');
check($sectionChunks[1]['headings'] === ['Sec B'], 'chunk: second headings = Sec B');
check(($sectionChunks[1]['pages'] ?? []) === [2], 'chunk: pages list');

$nested = new DoclingDocument('nested');
$nested->addText('A', TextItem::LABEL_TITLE, 1);
$nested->addText('B', TextItem::LABEL_SECTION, 2);
$nested->addText('C', TextItem::LABEL_SECTION, 3);
$nested->addText('body', TextItem::LABEL_PARAGRAPH, 0);
$nestedChunks = $nested->chunks(500, 0);
check(count($nestedChunks) === 1, 'chunk: nested headings -> 1 chunk');
check($nestedChunks[0]['headings'] === ['A', 'B', 'C'], 'chunk: heading path order');
check(str_starts_with($nestedChunks[0]['text'], 'A > B > C'), 'chunk: heading path prefix');

// ---------------------------------------------------------------------------
section('Chunker: size budget, splitting, overlap, unicode');

$long = new DoclingDocument('long');
$long->addText(str_repeat('word ', 60), TextItem::LABEL_PARAGRAPH, 0, 1);
$longChunks = $long->chunks(100, 0);
check(count($longChunks) >= 3, 'chunk: long text split into >=3 (' . count($longChunks) . ')');

$maxLen = 0;
foreach ($longChunks as $chunk) {
    $maxLen = max($maxLen, mb_strlen($chunk['text']));
}
check($maxLen <= 100, 'chunk: no chunk exceeds budget (' . $maxLen . ')');

$wordBreak = true;
foreach ($longChunks as $chunk) {
    if (preg_match('/\bwor$/', rtrim($chunk['text'])) === 1) {
        $wordBreak = false;
    }
}
check($wordBreak, 'chunk: splits on word boundaries');

$overlapDoc = new DoclingDocument('overlap');
$p1 = str_repeat('a', 60);
$p2 = str_repeat('b', 60);
$overlapDoc->addText($p1, TextItem::LABEL_PARAGRAPH, 0);
$overlapDoc->addText($p2, TextItem::LABEL_PARAGRAPH, 0);
$overlapChunks = $overlapDoc->chunks(70, 10);
check(count($overlapChunks) === 2, 'chunk: overlap -> 2 chunks');
check(str_starts_with($overlapChunks[1]['text'], str_repeat('a', 10)), 'chunk: overlap carries tail into next');

$unicode = new DoclingDocument('unicode');
$unicode->addText(str_repeat('ặ', 250), TextItem::LABEL_PARAGRAPH, 0);
$unicodeChunks = $unicode->chunks(100, 0);
check(count($unicodeChunks) === 3, 'chunk: unicode split by characters (' . count($unicodeChunks) . ')');

$unicodeTotal = 0;
foreach ($unicodeChunks as $chunk) {
    $unicodeTotal += mb_strlen($chunk['text']);
}
check($unicodeTotal === 250, 'chunk: unicode characters preserved (' . $unicodeTotal . ')');

// ---------------------------------------------------------------------------
section('Chunker: tables, pictures, lists, refs');

$rich = new DoclingDocument('rich');
$rich->addText('H', TextItem::LABEL_TITLE, 1);
$rich->addText('first', TextItem::LABEL_LIST, 0, 1);
$rich->addText('second', TextItem::LABEL_LIST, 0, 1);
$rich->addTable([[['t' => 'k'], ['t' => 'v']], [['t' => 'x'], ['t' => 'y']]], [], 1);
$rich->addPicture('p.png', ['A photo'], 1);

$richChunks = $rich->chunks(500, 0);
check(count($richChunks) === 1, 'chunk: rich doc -> 1 chunk');
check(str_contains($richChunks[0]['text'], '- first'), 'chunk: list prefixed');
check(str_contains($richChunks[0]['text'], 'k | v'), 'chunk: table flattened to pipes');
check(str_contains($richChunks[0]['text'], '[A photo]'), 'chunk: picture caption');
check(count($richChunks[0]['refs']) >= 3, 'chunk: refs collected');

$direct = (new Chunker(50, 0))->chunk($single);
check(count($direct) === 1, 'chunker: usable directly');

// ---------------------------------------------------------------------------
section('Layout bounding boxes');

$analyzer = new LayoutAnalyzer(ConvertOptions::make());
$lines = [
    new Line('Big Heading', 50, 20, 300, 26, 24),
    new Line('Body line one', 50, 60, 400, 12, 10),
    new Line('Body line two', 50, 78, 400, 12, 10),
];
$blocks = $analyzer->analyze($lines, 612.0);

check($blocks !== [], 'layout: produced blocks');

$allHaveBbox = true;
$ordered = true;
$headingBbox = null;

foreach ($blocks as $block) {
    if (!isset($block['bbox']) || !is_array($block['bbox'])) {
        $allHaveBbox = false;
        continue;
    }

    $bbox = $block['bbox'];

    if (($bbox['l'] ?? 1) > ($bbox['r'] ?? 0) || ($bbox['t'] ?? 1) > ($bbox['b'] ?? 0)) {
        $ordered = false;
    }

    if (($bbox['coord_origin'] ?? '') !== 'TOPLEFT') {
        $ordered = false;
    }

    if (($block['text'] ?? '') === 'Big Heading') {
        $headingBbox = $bbox;
    }
}

check($allHaveBbox, 'layout: every block has bbox');
check($ordered, 'layout: bbox ordered + TOPLEFT');
check($headingBbox !== null && (float) $headingBbox['t'] === 20.0, 'layout: heading bbox top = 20');

// Font changes inside a word must not introduce a space; real spaces stored
// on the run must be preserved (validated on a 186-page contract PDF).
$joined = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line('M', 50, 20, 10, 12, 10, 'A', false, false),
    new Line('ẫu', 60, 20, 20, 12, 10, 'B', false, false),
], 612.0);
$joinedText = $joined[0]['text'] ?? '';
check(str_contains($joinedText, 'Mẫu'), 'layout: font-split word joined');
check(!str_contains($joinedText, 'M ẫu'), 'layout: no space inside word');

$spaced = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line('sự', 50, 20, 10, 12, 10, 'A', false, true),
    new Line('kiện', 60, 20, 20, 12, 10, 'B', false, false),
], 612.0);
check(str_contains($spaced[0]['text'] ?? '', 'sự kiện'), 'layout: real space preserved');

// A fully bold line is a title ("Điều 3. Thời hạn hợp tác"); the paragraph
// that follows is its own block.
$boldTitle = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line('Điều 3. Thời hạn', 50, 20, 200, 12, 10, 'A', false, false, true),
    new Line('Thời hạn hợp tác dự kiến là 2 năm.', 50, 38, 400, 12, 10, 'B'),
], 612.0);
check(($boldTitle[0]['label'] ?? '') === TextItem::LABEL_SECTION, 'layout: bold line -> section header');
check(count($boldTitle) === 2, 'layout: bold title split from body');

// Numbered clauses and bullet glyphs are list items, never headings.
$clauses = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line('1. Bên A thanh toán trong 30 ngày.', 50, 20, 400, 12, 10),
    new Line('- Tiền mặt hoặc chuyển khoản.', 50, 60, 400, 12, 10),
], 612.0);
check(($clauses[0]['label'] ?? '') === TextItem::LABEL_LIST, 'layout: numbered clause -> list item');
check(($clauses[0]['text'] ?? '') === '1. Bên A thanh toán trong 30 ngày.', 'layout: numbering kept in text');
check(($clauses[1]['label'] ?? '') === TextItem::LABEL_LIST, 'layout: bullet glyph -> list item');
check(($clauses[1]['text'] ?? '') === 'Tiền mặt hoặc chuyển khoản.', 'layout: bullet glyph stripped');

$tocLines = [];

for ($index = 1; $index <= 8; $index++) {
    $tocLines[] = new Line("Entry {$index} ......... {$index}", 50, 20 + ($index - 1) * 16, 200, 12, 10);
}

$toc = (new LayoutAnalyzer(ConvertOptions::make()))->analyze($tocLines, 612.0);
check(($toc[0]['type'] ?? '') === 'table', 'layout: toc detected as table');
check(count($toc[0]['grid'] ?? []) === 8, 'layout: toc keeps one row per entry');

// PDF has no newline characters: visual lines must be reconstructed as \n
// inside a paragraph, without introducing blank lines.
$visual = (new LayoutAnalyzer(ConvertOptions::make()->withExtra(['preserve_line_breaks' => true])))->analyze([
    new Line('first visual line', 50, 20, 400, 12, 10),
    new Line('second visual line', 50, 38, 400, 12, 10),
], 612.0);
check(
    str_contains($visual[0]['text'] ?? '', "first visual line  \nsecond visual line"),
    'layout: optional hard breaks per visual line'
);

$flat = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line('first visual line', 50, 20, 400, 12, 10),
    new Line('second visual line', 50, 38, 400, 12, 10),
], 612.0);
check(
    str_contains($flat[0]['text'] ?? '', 'first visual line second visual line'),
    'layout: default matches docling (one line per paragraph)'
);

$parenthesis = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line(str_repeat('nội dung văn bản và ', 20) . 'Miền Trung', 50, 20, 520, 12, 10),
    new Line('(MCAC) đã tập hợp, điều chỉnh sơ bộ.', 50, 200, 520, 12, 12),
], 612.0);
check(count($parenthesis) === 1, 'layout: parenthesis continuation merged');
check(str_contains($parenthesis[0]['text'] ?? '', '(MCAC) đã tập hợp'), 'layout: parenthesis text joined');

$uppercase = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line(str_repeat('nội dung văn bản và ', 20) . 'thành phố Đà', 50, 20, 520, 12, 10),
    new Line('Nẵng; điện thoại: 0236 3656799.', 50, 200, 520, 12, 12),
], 612.0);
check(count($uppercase) === 1, 'layout: uppercase continuation merged after unterminated line');
check(($uppercase[0]['label'] ?? '') === TextItem::LABEL_PARAGRAPH, 'layout: uppercase continuation not heading');

// A lowercase continuation line in a slightly larger font must not become a
// heading; it is merged into the previous paragraph.
$longBody = str_repeat('nội dung văn bản và ', 20) . 'của (các)';
$merged = (new LayoutAnalyzer(ConvertOptions::make()))->analyze([
    new Line($longBody, 50, 20, 520, 12, 10),
    new Line('bên còn lại. Mặc dù có tầm quan trọng như vậy, song trên thực tế các điều khoản trong', 50, 200, 520, 12, 12),
], 612.0);
check(count($merged) === 1, 'layout: continuation merged into paragraph');
check(($merged[0]['label'] ?? '') === TextItem::LABEL_PARAGRAPH, 'layout: lowercase continuation not heading');
check(str_contains($merged[0]['text'] ?? '', 'bên còn lại'), 'layout: continuation text preserved');

// ---------------------------------------------------------------------------
section('Language detection: scripts');

$scripts = [
    'LATIN' => 'Hello world',
    'CYRILLIC' => 'Привет мир',
    'ARABIC' => 'مرحبا بالعالم',
    'HEBREW' => 'שלום עולם',
    'THAI' => 'สวัสดีชาวโลก',
    'DEVANAGARI' => 'नमस्ते दुनिया',
    'HAN' => '你好世界',
    'JAPANESE' => 'こんにちは世界',
    'HANGUL' => '안녕하세요',
    'GREEK' => 'Γειά σου κόσμε',
    'TAMIL' => 'வணக்கம் உலகம்',
    'BENGALI' => 'হ্যালো বিশ্ব',
    'TELUGU' => 'హలో ప్రపంచం',
    'KANNADA' => 'ನಮಸ್ಕಾರ ವಿಶ್ವ',
    'MALAYALAM' => 'ഹലോ ലോകം',
    'GUJARATI' => 'નમસ્તે દુનિયા',
    'GURMUKHI' => 'ਸਤ ਸ੍ਰੀ ਅਕਾਲ',
    'MYANMAR' => 'မင်္ဂလာပါကမ္ဘာ',
    'KHMER' => 'សួស្តី​ពិភពលោក',
    'LAO' => 'ສະບາຍດີໂລກ',
    'SINHALA' => 'හෙලෝ වර්ල්ඩ්',
    'ETHIOPIC' => 'ሰላም ዓለም',
];

foreach ($scripts as $expected => $sample) {
    check(LanguageDetector::script($sample) === $expected, "script: {$expected}");
}

check(LanguageDetector::script('12345 !!!') === null, 'script: no letters -> null');
check(LanguageDetector::scriptFromOsd("Script: Latin\nScript confidence: 3.0") === 'LATIN', 'osd: Latin');
check(LanguageDetector::scriptFromOsd('Script: Cyrillic') === 'CYRILLIC', 'osd: Cyrillic');
check(LanguageDetector::scriptFromOsd('Script: Korean') === 'HANGUL', 'osd: Korean -> HANGUL');
check(LanguageDetector::scriptFromOsd('nothing here') === null, 'osd: invalid -> null');

// ---------------------------------------------------------------------------
section('Language detection: Latin + non-Latin guess');

$languages = [
    'vie' => 'Tôi là kỹ sư phần mềm và đây là hồ sơ xin việc của tôi',
    'eng' => 'This is the report and it is ready for the project',
    'deu' => 'Das ist der Bericht und er ist nicht fertig für die Prüfung',
    'fra' => 'Le rapport est dans une boîte et pour les autres',
    'spa' => 'El informe está para los niños y las niñas',
    'ita' => 'Il rapporto è della società e sono per gli utenti',
    'por' => 'Não é uma escolha para os cidadãos com dos recursos',
    'pol' => 'To jest książka dla niego oraz dla niej',
    'ces' => 'Je to zpráva pro který je připraven',
    'tur' => 'Bu rapor ığdır ve bir şey için olarak ile',
    'hun' => 'Ez egy jelentés és nem hogy ő',
    'ron' => 'Acesta este raportul și pentru care este gata',
    'swe' => 'Det är en rapport och att för med',
    'rus' => 'Это отчет и в нем не что для',
    'ukr' => 'Це звіт і що для не',
    'ara' => 'هذا تقرير في من على إلى',
    'heb' => 'זה דוח של את על עם',
    'hin' => 'यह रिपोर्ट है और के में',
];

foreach ($languages as $expected => $sample) {
    check(LanguageDetector::guess($sample) === $expected, "guess: {$expected}");
}

check(LanguageDetector::isLatin('eng') === true, 'isLatin: eng');
check(LanguageDetector::isLatin('vie') === true, 'isLatin: vie');
check(LanguageDetector::isLatin('rus') === false, 'isLatin: rus');
check(LanguageDetector::isLatin('chi_sim') === false, 'isLatin: chi_sim');

check(
    LanguageDetector::candidates('CYRILLIC', ['eng', 'rus', 'ukr']) === ['rus', 'ukr'],
    'candidates: Cyrillic narrowed to rus/ukr'
);
check(
    LanguageDetector::candidates('HAN', ['eng', 'chi_sim']) === ['chi_sim'],
    'candidates: Han narrowed to chi_sim'
);
check(
    (LanguageDetector::candidates('LATIN', ['eng', 'vie', 'deu'])[0] ?? null) === 'vie',
    'candidates: Latin prefers vie first'
);

// ---------------------------------------------------------------------------
section('Format conversion');

$options = ConvertOptions::make()->withOcr(false);

$htmlFile = $tmp . '/in.html';
file_put_contents(
    $htmlFile,
    '<html><body><h1>Head</h1><p>Para text</p>'
    . '<table><tr><th>H</th></tr><tr><td>V</td></tr></table>'
    . '<img src="x.png" alt="pic"></body></html>'
);

$converter = Converter::make($options);
$converted = $converter->convert($htmlFile);
check(!$converted->isEmpty(), 'convert: html non-empty');
check(str_contains($converted->markdown(), 'Head'), 'convert: html -> markdown');
check(count($converted->tables()) >= 1, 'convert: html table');

$converter->toFile($htmlFile, $tmp . '/out.html', 'html');
$converter->toFile($htmlFile, $tmp . '/out.dclt', 'doctags');
check(is_file($tmp . '/out.html') && filesize($tmp . '/out.html') > 0, 'toFile: html written');
check(is_file($tmp . '/out.dclt') && filesize($tmp . '/out.dclt') > 0, 'toFile: doctags written');

$csvFile = $tmp . '/in.csv';
file_put_contents($csvFile, "name,qty\nalpha,1\nbeta,2\n");
$csv = Converter::make($options)->convert($csvFile);
check(count($csv->tables()) === 1, 'convert: csv -> one table');
$records = $csv->tables()[0]->toRecords();
check(($records[0]['name'] ?? '') === 'alpha', 'convert: csv records header-aware');

$mdFile = $tmp . '/in.md';
file_put_contents($mdFile, "# Title\n\nA paragraph.\n\n| a | b |\n|---|---|\n| 1 | 2 |\n");
$mdDoc = Converter::make($options)->convert($mdFile);
check(str_contains($mdDoc->markdown(), 'Title'), 'convert: markdown roundtrip');
check(count($mdDoc->tables()) >= 1, 'convert: markdown table');

if (class_exists('ZipArchive')) {
    $docxFile = $tmp . '/in.docx';
    makeDocx($docxFile);
    $docx = Converter::make($options)->convert($docxFile);
    check(!$docx->isEmpty(), 'convert: docx non-empty');
    check(str_contains($docx->markdown(), 'Docx Title'), 'convert: docx heading');
    check(count($docx->tables()) === 1, 'convert: docx table');
} else {
    echo "  (skip docx: ext-zip missing)\n";
}

// ---------------------------------------------------------------------------
section('Edge cases');

$edge = new DoclingDocument('edge');
$edge->addText('   ', TextItem::LABEL_PARAGRAPH, 0);
check($edge->markdown() === '', 'edge: whitespace-only text renders nothing');

$deep = new DoclingDocument('deep');
$deep->addText('Too Deep', TextItem::LABEL_SECTION, 99);
check(str_contains($deep->markdown(), '######'), 'edge: heading level clamped to 6');
check(str_contains($deep->toHtml(), '<h6>'), 'edge: html heading clamped to 6');

$chars = new DoclingDocument('unicode');
$chars->addText('Tiếng Việt có dấu', TextItem::LABEL_PARAGRAPH, 0);
check(str_contains($chars->toHtml(), 'Tiếng Việt có dấu'), 'edge: unicode preserved in html');
check(str_contains($chars->toDocTags(), 'Tiếng Việt có dấu'), 'edge: unicode preserved in doctags');

$quotes = new DoclingDocument('quotes');
$quotes->addPicture('a"b.png', ['cap "quote"']);
check(str_contains($quotes->toHtml(), 'alt="' . ent('cap "quote"') . '"'), 'edge: attribute quotes escaped');

// ---------------------------------------------------------------------------
section('Document pages + section groups');

$paged = new DoclingDocument('paged');
$paged->addPage(1, 612.0, 792.0);
$paged->addPage(2, 595.0, 842.0, 'pages/2.png');
$paged->addText('Root', TextItem::LABEL_TITLE, 1, 1);
$paged->addText('body one', TextItem::LABEL_PARAGRAPH, 0, 1);
$paged->addText('Child', TextItem::LABEL_SECTION, 2, 2);
$paged->addText('body two', TextItem::LABEL_PARAGRAPH, 0, 2);
$paged->addTable([[['t' => 'x']]], [], 2);

check(count($paged->pages()) === 2, 'pages: two recorded');
check(($paged->pages()[1]['size']['width'] ?? 0) === 612.0, 'pages: size width');
check(($paged->pages()[2]['image'] ?? '') === 'pages/2.png', 'pages: image uri');

$pagedArray = $paged->toArray();

check(isset($pagedArray['pages']['1']['size']), 'json: pages emitted');
check(!isset($pagedArray['pages'][0]), 'json: pages keyed by page number');

$groups = $pagedArray['groups'] ?? [];

check(count($groups) === 2, 'groups: two sections (' . count($groups) . ')');
check(($groups[0]['name'] ?? '') === 'Root', 'groups: root name');
check(($groups[1]['name'] ?? '') === 'Child', 'groups: child name');
check(in_array('#/texts/1', $groups[0]['children'] ?? [], true), 'groups: root children include body');
check(in_array('#/tables/0', $groups[1]['children'] ?? [], true), 'groups: child children include table');

check(count(DoclingDocument::fromArray($pagedArray)->pages()) === 2, 'pages: roundtrip');

$pagedJsonFile = $tmp . '/paged.json';
$paged->saveJson($pagedJsonFile);
$pagedDecoded = json_decode((string) file_get_contents($pagedJsonFile), true);

check(isset($pagedDecoded['pages']['1']), 'saveJson: pages present');
check(isset($pagedDecoded['groups'][0]), 'saveJson: groups present');

// ---------------------------------------------------------------------------
section('LaTeX + CSV export');

$latex = $doc->toLatex();

check(str_contains($latex, '\\documentclass{article}'), 'latex: documentclass');
check(str_contains($latex, '\\section{The Title}'), 'latex: section');
check(str_contains($latex, '\\subsection{Intro}'), 'latex: subsection');
check(str_contains($latex, '\\begin{itemize}'), 'latex: itemize');
check(str_contains($latex, '\\begin{tabular}'), 'latex: tabular');
check(str_contains($latex, '\\includegraphics'), 'latex: graphic');
check(str_contains($latex, '\\begin{verbatim}'), 'latex: verbatim');
check(str_contains($latex, '\\[E = mc^2\\]'), 'latex: formula');

$latexEscape = new DoclingDocument('esc');
$latexEscape->addText('50% & $x$ _y_ {z} #1', TextItem::LABEL_PARAGRAPH, 0);
$escaped = $latexEscape->toLatex();

check(str_contains($escaped, '\\%'), 'latex: escape percent');
check(str_contains($escaped, '\\&'), 'latex: escape ampersand');
check(str_contains($escaped, '\\$'), 'latex: escape dollar');
check(str_contains($escaped, '\\_'), 'latex: escape underscore');
check(str_contains($escaped, '\\{'), 'latex: escape brace');

$csvTable = new TableItem('#/tables/0', [
    [['t' => 'a'], ['t' => 'b,c']],
    [['t' => 'x"y'], ['t' => "line\nbreak"]],
]);
$csvText = $csvTable->toCsv();

check(str_contains($csvText, 'a,"b,c"'), 'csv: quotes comma cell');
check(str_contains($csvText, '"x""y"'), 'csv: doubles quotes');
check(str_contains($csvText, "\"line\nbreak\""), 'csv: quotes newline cell');

$latexFile = $tmp . '/out.tex';
Converter::make($options)->toFile($htmlFile, $latexFile, 'latex');
check(is_file($latexFile) && str_contains((string) file_get_contents($latexFile), '\\documentclass'), 'toFile: latex written');

// ---------------------------------------------------------------------------
section('Chunker: sentence boundaries + min merging');

$sent = new DoclingDocument('sent');
$sent->addText('Alpha one. Alpha two. Alpha three. Alpha four. Alpha five.', TextItem::LABEL_PARAGRAPH, 0);
$sentChunks = $sent->chunks(24, 0);
check(count($sentChunks) >= 2, 'chunk: sentence split produces multiple');
check(str_ends_with(rtrim($sentChunks[0]['text']), '.'), 'chunk: sentence boundary respected');

$mergeDoc = new DoclingDocument('merge');
$mergeDoc->addText(str_repeat('a', 20), TextItem::LABEL_PARAGRAPH, 0);
$mergeDoc->addText(str_repeat('b', 20), TextItem::LABEL_PARAGRAPH, 0);
check(count($mergeDoc->chunks(30, 0)) === 2, 'chunk: without min merge -> 2');
check(count($mergeDoc->chunks(30, 0, 25)) === 1, 'chunk: min merge -> 1');

$mergeHeading = new DoclingDocument('mh');
$mergeHeading->addText('S1', TextItem::LABEL_SECTION, 1);
$mergeHeading->addText(str_repeat('a', 20), TextItem::LABEL_PARAGRAPH, 0);
$mergeHeading->addText('S2', TextItem::LABEL_SECTION, 1);
$mergeHeading->addText(str_repeat('b', 20), TextItem::LABEL_PARAGRAPH, 0);
check(count($mergeHeading->chunks(30, 0, 25)) === 2, 'chunk: min merge respects headings');

// ---------------------------------------------------------------------------
section('Hardening: zip, SSRF, size');

if (class_exists('ZipArchive')) {
    $manyZip = $tmp . '/many.zip';
    $z = new ZipArchive();

    if ($z->open($manyZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        for ($i = 0; $i < 6; $i++) {
            $z->addFromString("f{$i}.txt", 'x');
        }
        $z->close();

        $blocked = false;

        try {
            Zip::assertSafe($manyZip, 3, 1024);
        } catch (\Throwable) {
            $blocked = true;
        }

        check($blocked, 'zip: entry limit enforced');
    }

    $bigZip = $tmp . '/big.zip';
    $z2 = new ZipArchive();

    if ($z2->open($bigZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $z2->addFromString('big.txt', str_repeat('a', 500));
        $z2->close();

        $blocked = false;

        try {
            Zip::assertSafe($bigZip, 100, 100);
        } catch (\Throwable) {
            $blocked = true;
        }

        check($blocked, 'zip: size limit enforced');
    }
} else {
    echo "  (skip zip guards: ext-zip missing)\n";
}

$ssrfBlocked = false;

try {
    Converter::make($options)->convert('http://127.0.0.1/secret.pdf');
} catch (\Throwable $exception) {
    $ssrfBlocked = str_contains($exception->getMessage(), 'private')
        || str_contains($exception->getMessage(), 'loopback');
}

check($ssrfBlocked, 'ssrf: loopback blocked');

putenv('DOCLING_MAX_BYTES=1');
$sizeBlocked = false;

try {
    Converter::make($options)->convert($mdFile);
} catch (\Throwable $exception) {
    $sizeBlocked = str_contains($exception->getMessage(), 'DOCLING_MAX_BYTES');
}
putenv('DOCLING_MAX_BYTES');

check($sizeBlocked, 'bytes: local file limit enforced');

// ---------------------------------------------------------------------------
section('PDF furniture + pages (poppler)');

if (Process::available('pdftohtml')) {
    $furniturePdf = $tmp . '/furniture.pdf';
    fixturePdf($furniturePdf, [
        [[12, 'ACME Confidential'], [11, 'Body page one text.'], [10, 'Page 1']],
        [[12, 'ACME Confidential'], [11, 'Body page two text.'], [10, 'Page 2']],
        [[12, 'ACME Confidential'], [11, 'Body page three text.'], [10, 'Page 3']],
    ]);

    $furn = Converter::make($options)->convert($furniturePdf);
    $furnMarkdown = $furn->markdown();

    check(!str_contains($furnMarkdown, 'ACME'), 'furniture: header removed');
    check(!str_contains($furnMarkdown, 'Page 1'), 'furniture: footer removed');
    check(str_contains($furnMarkdown, 'Body page one'), 'furniture: body kept');
    check(count($furn->pages()) === 3, 'pdf: pages recorded');

    $keep = ConvertOptions::make()->withOcr(false)->withExtra(['keep_furniture' => true]);
    $keptMarkdown = Converter::make($keep)->convert($furniturePdf)->markdown();
    check(str_contains($keptMarkdown, 'ACME'), 'furniture: keep_furniture opt-out');
    check(count($furn->furniture()) >= 1, 'furniture: recorded on the document');

    $pageEvents = [];
    $progress = ConvertOptions::make()->withOcr(false)->withProgress(
        static function (array $event) use (&$pageEvents): bool {
            if (($event['stage'] ?? '') === 'page') {
                $pageEvents[] = $event['page'] ?? 0;
            }

            return true;
        }
    );
    Converter::make($progress)->convert($furniturePdf);
    check(count($pageEvents) === 3, 'progress: one event per page');

    $cancel = ConvertOptions::make()->withOcr(false)->withProgress(static fn (array $event): bool => false);
    $cancelled = false;

    try {
        Converter::make($cancel)->convert($furniturePdf);
    } catch (\Throwable $exception) {
        $cancelled = str_contains($exception->getMessage(), 'cancelled');
    }

    check($cancelled, 'progress: returning false cancels');
} else {
    echo "  (skip pdf furniture: pdftohtml missing)\n";
}

// ---------------------------------------------------------------------------
section('New input formats: ODT / RTF / EPUB / EML');

if (class_exists('ZipArchive')) {
    $odt = $tmp . '/sample.odt';
    zipFile($odt, [
        'mimetype' => 'application/vnd.oasis.opendocument.text',
        'content.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<office:document-content
 xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
 xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"
 xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0">
 <office:body><office:text>
  <text:h text:outline-level="1">ODT Title</text:h>
  <text:p>First ODT paragraph.</text:p>
  <table:table>
   <table:table-row><table:table-cell><text:p>A</text:p></table:table-cell><table:table-cell><text:p>B</text:p></table:table-cell></table:table-row>
   <table:table-row><table:table-cell><text:p>1</text:p></table:table-cell><table:table-cell><text:p>2</text:p></table:table-cell></table:table-row>
  </table:table>
 </office:text></office:body>
</office:document-content>
XML,
    ]);

    $odtDoc = Converter::make($options)->convert($odt);
    $odtMarkdown = $odtDoc->markdown();

    check(str_contains($odtMarkdown, 'ODT Title'), 'odt: heading');
    check(str_contains($odtMarkdown, 'First ODT paragraph.'), 'odt: paragraph');
    check(count($odtDoc->tables()) === 1, 'odt: table');
    check(str_contains($odtMarkdown, '| A | B |'), 'odt: table content');

    $epub = $tmp . '/sample.epub';
    zipFile($epub, [
        'mimetype' => 'application/epub+zip',
        'META-INF/container.xml' => <<<'XML'
<?xml version="1.0"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles>
</container>
XML,
        'OEBPS/content.opf' => <<<'XML'
<?xml version="1.0"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Book</dc:title></metadata>
  <manifest><item id="c1" href="chap1.xhtml" media-type="application/xhtml+xml"/></manifest>
  <spine><itemref idref="c1"/></spine>
</package>
XML,
        'OEBPS/chap1.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><body><h1>EPUB Head</h1><p>EPUB body text.</p></body></html>',
    ]);

    $epubDoc = Converter::make($options)->convert($epub);
    $epubMarkdown = $epubDoc->markdown();

    check(str_contains($epubMarkdown, 'EPUB Head'), 'epub: chapter heading');
    check(str_contains($epubMarkdown, 'EPUB body text.'), 'epub: chapter body');
} else {
    echo "  (skip odt/epub: ext-zip missing)\n";
}

$rtf = $tmp . '/sample.rtf';
file_put_contents($rtf, <<<'RTFDOC'
{\rtf1\ansi\deff0
{\fonttbl{\f0 Helvetica;}}
\f0\fs24 RTF Title\par
\par
RTF first paragraph.\par
RTF second paragraph.\par
}
RTFDOC
);

$rtfMarkdown = Converter::make($options)->convert($rtf)->markdown();

check(str_contains($rtfMarkdown, 'RTF Title'), 'rtf: title text');
check(str_contains($rtfMarkdown, 'RTF first paragraph.'), 'rtf: first paragraph');
check(!str_contains($rtfMarkdown, 'fonttbl'), 'rtf: font table stripped');

$eml = $tmp . '/sample.eml';
file_put_contents($eml, "From: a@example.com\r\nTo: b@example.com\r\nSubject: EML Subject\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nEML body paragraph one.\r\n\r\nEML body paragraph two.\r\n");

$emlMarkdown = Converter::make($options)->convert($eml)->markdown();

check(str_contains($emlMarkdown, 'EML Subject'), 'eml: subject as title');
check(str_contains($emlMarkdown, 'EML body paragraph one.'), 'eml: plain body');

$emlHtml = $tmp . '/sample-html.eml';
file_put_contents($emlHtml, "Subject: HTML Mail\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"XYZ\"\r\n\r\n--XYZ\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nplain fallback\r\n--XYZ\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<html><body><h1>HTML Mail Head</h1><p>HTML body</p></body></html>\r\n--XYZ--\r\n");

$emlHtmlMarkdown = Converter::make($options)->convert($emlHtml)->markdown();

check(str_contains($emlHtmlMarkdown, 'HTML Mail Head'), 'eml: multipart html preferred');
check(str_contains($emlHtmlMarkdown, 'HTML body'), 'eml: html body');

// ---------------------------------------------------------------------------
section('Key-value + form items');

$kvDoc = new DoclingDocument('kv');
$kvDoc->addKeyValue('Invoice', 'INV-1', 2);
$kvDoc->addFormItem('Email', 'a@b.c', 2);

$kvArray = $kvDoc->toArray();

check(($kvArray['key_value_items'][0]['key'] ?? '') === 'Invoice', 'kv: json key');
check(($kvArray['key_value_items'][0]['value'] ?? '') === 'INV-1', 'kv: json value');
check(($kvArray['form_items'][0]['name'] ?? '') === 'Email', 'form: json name');
check(str_contains($kvDoc->markdown(), '**Invoice**: INV-1'), 'kv: markdown');
check(str_contains($kvDoc->plainText(), 'Invoice: INV-1'), 'kv: plain text');
check(str_contains($kvDoc->toHtml(), '<dl class="key-values">'), 'kv: html dl');
check(str_contains($kvDoc->toHtml(), '<dd>INV-1</dd>'), 'kv: html value');
check(str_contains($kvDoc->toHtml(), '<table class="form-items">'), 'form: html table');
check(str_contains($kvDoc->toDocTags(), '<key_value><key>Invoice</key><value>INV-1</value></key_value>'), 'kv: doctags');
check(str_contains($kvDoc->toDocTags(), '<form_item><name>Email</name>'), 'form: doctags');
check(str_contains($kvDoc->toLatex(), '\\textbf{Invoice}'), 'kv: latex');
check(str_contains($kvDoc->chunks()[0]['text'] ?? '', 'Invoice: INV-1'), 'kv: chunk');

$kvJsonFile = $tmp . '/kv.json';
$kvDoc->saveJson($kvJsonFile);
$kvDecoded = json_decode((string) file_get_contents($kvJsonFile), true);
check(isset($kvDecoded['key_value_items'][0]), 'kv: saveJson');
check(isset($kvDecoded['form_items'][0]), 'form: saveJson');

$kvRestored = DoclingDocument::fromArray($kvArray);
check(count($kvRestored->keyValues()) === 1, 'kv: roundtrip');
check(count($kvRestored->formItems()) === 1, 'form: roundtrip');

// ---------------------------------------------------------------------------
section('Chunker: token-aware measure');

$wordCount = static function (string $text): int {
    $trimmed = trim($text);

    return $trimmed === '' ? 0 : count(preg_split('/\s+/u', $trimmed) ?: []);
};

$wordsDoc = new DoclingDocument('words');
$wordsDoc->addText('one two three four five six seven eight nine ten', TextItem::LABEL_PARAGRAPH, 0);
$tokenChunks = $wordsDoc->chunks(3, 0, 0, $wordCount);

check(count($tokenChunks) >= 3, 'chunk: token budget splits (' . count($tokenChunks) . ')');

$withinBudget = true;

foreach ($tokenChunks as $chunk) {
    if ($wordCount($chunk['text']) > 3) {
        $withinBudget = false;
    }
}

check($withinBudget, 'chunk: each token chunk within budget');

// ---------------------------------------------------------------------------
section('Groups: parent links');

$parentGroups = $pagedArray['groups'] ?? [];

check(array_key_exists('parent', $parentGroups[0] ?? []) && $parentGroups[0]['parent'] === null, 'groups: root has null parent');
check(($parentGroups[1]['parent'] ?? '') === '#/groups/0', 'groups: child points at parent');

// ---------------------------------------------------------------------------
section('Furniture collection');

$furnDoc = new DoclingDocument('f');
$furnDoc->addFurniture('ACME Confidential', 1);
$furnDoc->addFurniture('ACME Confidential', 2);
$furnDoc->addFurniture('Page 1', 1);

check(count($furnDoc->furniture()) === 2, 'furniture: deduplicated by text');

$furnArray = $furnDoc->toArray();
check(isset($furnArray['furniture']['#/furniture/0']), 'furniture: in json');

$furnFile = $tmp . '/furniture.json';
$furnDoc->saveJson($furnFile);
$furnDecoded = json_decode((string) file_get_contents($furnFile), true);
check(isset($furnDecoded['furniture']['#/furniture/0']), 'furniture: in saveJson');
check(count(DoclingDocument::fromArray($furnArray)->furniture()) === 2, 'furniture: roundtrip');

// ---------------------------------------------------------------------------
section('Edge cases: empty / malformed documents');

$blank = new DoclingDocument('blank');

check($blank->chunks() === [], 'edge: empty chunks');
check($blank->toDocTags() === '', 'edge: empty doctags');
check(str_contains($blank->toHtml(), '<main>'), 'edge: empty html still well-formed');
check(str_contains($blank->toLatex(), '\\documentclass'), 'edge: empty latex well-formed');
check(($blank->toArray()['texts'] ?? null) === [], 'edge: empty json texts');

$restoredBlank = DoclingDocument::fromArray([]);
check($restoredBlank->name() === 'document', 'edge: fromArray([]) defaults name');
check($restoredBlank->isEmpty(), 'edge: fromArray([]) empty');

$noUri = new DoclingDocument('no-uri');
$noUri->addPicture('', []);
check(str_contains($noUri->markdown(), '<!-- image -->'), 'edge: picture placeholder like docling');
check(!str_contains($noUri->toHtml(), '<img'), 'edge: picture without uri no img');

$emptyTable = new TableItem('#/tables/0', []);
check($emptyTable->toCsv() === '', 'edge: empty table csv');
check($emptyTable->numRows() === 0, 'edge: empty table rows');
check(($emptyTable->toArray()['data']['num_rows'] ?? -1) === 0, 'edge: empty table json');

$semicolon = new TableItem('#/tables/1', [[['t' => 'x;y'], ['t' => 'z']]]);
check(str_contains($semicolon->toCsv(';'), '"x;y";z'), 'edge: csv custom delimiter');

// ---------------------------------------------------------------------------
section('Edge cases: rendering');

$lists = new DoclingDocument('lists');
$lists->addText('one', TextItem::LABEL_LIST);
$lists->addText('two', TextItem::LABEL_LIST);
$lists->addText('break', TextItem::LABEL_PARAGRAPH);
$lists->addText('three', TextItem::LABEL_LIST);
$listHtml = $lists->toHtml();
check(substr_count($listHtml, '<ul>') === 2, 'edge: lists split around paragraph');

$escaping = new DoclingDocument('esc');
$escaping->addKeyValue('<k>', 'a&b');
check(str_contains($escaping->toHtml(), ent('<k>')), 'edge: kv html key escaped');
check(str_contains($escaping->toHtml(), 'a&' . 'amp;b'), 'edge: kv html value escaped');
check(str_contains($escaping->toDocTags(), entTags('<k>')), 'edge: kv doctags escaped');

$latexSpecials = new DoclingDocument('latex');
$latexSpecials->addText('a\\b ~ c ^ d', TextItem::LABEL_PARAGRAPH);
$latexText = $latexSpecials->toLatex();
check(str_contains($latexText, '\\textbackslash{}'), 'edge: latex backslash');
check(str_contains($latexText, '\\textasciitilde{}'), 'edge: latex tilde');
check(str_contains($latexText, '\\textasciicircum{}'), 'edge: latex caret');

// ---------------------------------------------------------------------------
section('Edge cases: chunking');

$zeroMeasure = new DoclingDocument('zero');
$zeroMeasure->addText('no budget ever exceeded', TextItem::LABEL_PARAGRAPH);
$zeroChunks = $zeroMeasure->chunks(10, 0, 0, static fn (string $text): int => 0);
check(count($zeroChunks) === 1, 'edge: zero measure cannot loop forever');

$duplicate = new DoclingDocument('dup');
$duplicate->addText('Same', TextItem::LABEL_SECTION, 1);
$duplicate->addText('first', TextItem::LABEL_PARAGRAPH);
$duplicate->addText('Same', TextItem::LABEL_SECTION, 1);
$duplicate->addText('second', TextItem::LABEL_PARAGRAPH);
check(count($duplicate->chunks(500, 0)) === 2, 'edge: duplicate headings make two chunks');

$noSpaces = new DoclingDocument('nospace');
$noSpaces->addText(str_repeat('x', 250), TextItem::LABEL_PARAGRAPH);
$noSpaceChunks = $noSpaces->chunks(100, 0);
check(count($noSpaceChunks) === 3, 'edge: long word hard-splits');
check(mb_strlen($noSpaceChunks[0]['text']) <= 100, 'edge: hard split respects budget');

$pictureOnly = new DoclingDocument('pic');
$pictureOnly->addPicture('x.png', ['Only caption']);
check(($pictureOnly->chunks()[0]['text'] ?? '') === '[Only caption]', 'edge: picture-only chunk');

$clamped = new Chunker(10, 0, 100);
check(count($clamped->chunk($zeroMeasure)) >= 1, 'edge: minChars clamps to maxChars');

// ---------------------------------------------------------------------------
section('Edge cases: options + mime');

$readerStages = [];
$readerProgress = ConvertOptions::make()->withOcr(false)->withProgress(
    static function (array $event) use (&$readerStages): bool {
        $readerStages[] = (string) ($event['stage'] ?? '');
        return true;
    }
);
Converter::make($readerProgress)->convert($htmlFile);
check(in_array('reader', $readerStages, true), 'progress: reader start for non-pdf');
check(in_array('reader_done', $readerStages, true), 'progress: reader done for non-pdf');

$invalidLayout = false;

try {
    ConvertOptions::make()->withLayout('nonsense');
} catch (\InvalidArgumentException) {
    $invalidLayout = true;
}

check($invalidLayout, 'edge: invalid layout rejected');
check(Mime::extension('https://x/a.PDF?q=1') === 'pdf', 'mime: url extension lowercased');
check(Mime::fromPath('x.unknown') === 'application/octet-stream', 'mime: unknown type');
check(Mime::isKnown('a.odt') && Mime::isKnown('a.epub') && Mime::isKnown('a.rtf'), 'mime: new formats known');

if (is_file($tmp . '/in.docx')) {
    $zipSafe = true;

    try {
        Zip::assertSafe($tmp . '/in.docx');
    } catch (\Throwable) {
        $zipSafe = false;
    }

    check($zipSafe, 'zip: normal docx passes guard');
}

// ---------------------------------------------------------------------------
section('Edge cases: new readers');

if (class_exists('ZipArchive')) {
    $odtList = $tmp . '/list.odt';
    zipFile($odtList, [
        'mimetype' => 'application/vnd.oasis.opendocument.text',
        'content.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">
 <office:body><office:text>
  <text:list><text:list-item><text:p>list alpha</text:p></text:list-item><text:list-item><text:p>list beta</text:p></text:list-item></text:list>
  <text:p>after list</text:p>
 </office:text></office:body>
</office:document-content>
XML,
    ]);
    $odtListMarkdown = Converter::make($options)->convert($odtList)->markdown();
    check(str_contains($odtListMarkdown, 'list alpha'), 'edge: odt list item');
    check(str_contains($odtListMarkdown, 'after list'), 'edge: odt paragraph after list');

    $epubFallback = $tmp . '/nospine.epub';
    zipFile($epubFallback, [
        'chap1.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><body><h1>Fallback Head</h1><p>Fallback body.</p></body></html>',
    ]);
    $epubFallbackMarkdown = Converter::make($options)->convert($epubFallback)->markdown();
    check(str_contains($epubFallbackMarkdown, 'Fallback Head'), 'edge: epub fallback without opf');
} else {
    echo "  (skip odt/epub edge: ext-zip missing)\n";
}

$base64Eml = $tmp . '/base64.eml';
file_put_contents(
    $base64Eml,
    "Subject: Base64 Mail\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . base64_encode('Base64 body text.') . "\r\n"
);
$base64Markdown = Converter::make($options)->convert($base64Eml)->markdown();
check(str_contains($base64Markdown, 'Base64 body text.'), 'edge: eml base64 body');

$qpEml = $tmp . '/qp.eml';
file_put_contents(
    $qpEml,
    "Subject: QP Mail\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nQuoted=20body=20text.\r\n"
);
$qpMarkdown = Converter::make($options)->convert($qpEml)->markdown();
check(str_contains($qpMarkdown, 'Quoted body text.'), 'edge: eml quoted-printable');

$rtfUnicode = $tmp . '/unicode.rtf';
file_put_contents($rtfUnicode, "{\\rtf1\\ansi Unicode euro \\u8364? and e-acute \\'e9.\\par}");
$rtfUnicodeMarkdown = Converter::make($options)->convert($rtfUnicode)->markdown();
check(str_contains($rtfUnicodeMarkdown, '€'), 'edge: rtf \\u code point');
check(str_contains($rtfUnicodeMarkdown, 'é'), 'edge: rtf codepage escape');

echo "\n" . str_repeat('-', 78) . "\n";
printf("%d checks, %d failure(s)\n", $checks, $failures);
echo $failures === 0 ? "ALL FEATURE CHECKS PASSED\n" : "FEATURE CHECKS FAILED\n";

exit($failures === 0 ? 0 : 1);
