<?php

declare(strict_types=1);

/**
 * All-formats correctness + structural parity vs Python docling.
 *
 * Generates one fixture per supported format, converts it with docling-php,
 * validates the DoclingDocument structure (body $refs resolve, counts), then
 * runs Python docling on the same files and compares:
 *   - normalised token overlap of the markdown
 *   - structural invariants (docling's own export must satisfy them too)
 *   - collection coverage (if docling found tables/text, we must too)
 *
 * Run: php tests/all_formats.php
 */

$root = dirname(__DIR__);
$vendor = $root . '/vendor/autoload.php';

if (is_file($vendor)) {
    require $vendor;
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'DoclingPhp\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;

$tmp = __DIR__ . '/tmp/allformats';

if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "  ✗ {$message}\n";
    }
}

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

function makePdf(string $path): void
{
    $pages = [
        [[24, 'All Formats Report'], [12, 'Section One'], [11, 'Paragraph text on page one.']],
        [[12, 'Section Two'], [11, 'Paragraph text on page two.']],
    ];

    $kids = [];
    $objects = [];
    $next = 4;

    foreach ($pages as $texts) {
        $pageObject = $next++;
        $contentObject = $next++;
        $kids[] = $pageObject . ' 0 R';
        $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentObject . ' 0 R >>';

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

function makeDocx(string $path): void
{
    zipFile($path, [
        '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Docx Title</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Docx paragraph body.</w:t></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>H1</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>H2</w:t></w:r></w:p></w:tc></w:tr>'
            . '<w:tr><w:tc><w:p><w:r><w:t>v1</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>v2</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>',
    ]);
}

function makePptx(string $path): void
{
    $slide = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
        . '<p:cSld><p:spTree>'
        . '<p:sp><p:nvSpPr><p:nvPr><p:ph type="title"/></p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>Slide Title</a:t></a:r></a:p></p:txBody></p:sp>'
        . '<p:sp><p:txBody><a:p><a:r><a:t>Slide body text.</a:t></a:r></a:p></p:txBody></p:sp>'
        . '<p:graphicFrame><a:graphic><a:graphicData><a:tbl>'
        . '<a:tr><a:tc><a:txBody><a:p><a:r><a:t>H1</a:t></a:r></a:p></a:txBody></a:tc><a:tc><a:txBody><a:p><a:r><a:t>H2</a:t></a:r></a:p></a:txBody></a:tc></a:tr>'
        . '<a:tr><a:tc><a:txBody><a:p><a:r><a:t>v1</a:t></a:r></a:p></a:txBody></a:tc><a:tc><a:txBody><a:p><a:r><a:t>v2</a:t></a:r></a:p></a:txBody></a:tc></a:tr>'
        . '</a:tbl></a:graphicData></a:graphic></p:graphicFrame>'
        . '</p:spTree></p:cSld></p:sld>';

    zipFile($path, ['ppt/slides/slide1.xml' => $slide]);
}

function makeXlsx(string $path): void
{
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    zipFile($path, [
        'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst xmlns="' . $main . '"><si>Name</si><si>Qty</si><si>alpha</si><si>1</si></sst>',
        'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet xmlns="' . $main . '"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>3</v></c></row>'
            . '</sheetData></worksheet>',
    ]);
}

function makeOdt(string $path): void
{
    zipFile($path, [
        'mimetype' => 'application/vnd.oasis.opendocument.text',
        'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0">'
            . '<office:body><office:text>'
            . '<text:h text:outline-level="1">ODT Title</text:h>'
            . '<text:p>ODT paragraph body.</text:p>'
            . '<table:table><table:table-row><table:table-cell><text:p>H1</text:p></table:table-cell><table:table-cell><text:p>H2</text:p></table:table-cell></table:table-row>'
            . '<table:table-row><table:table-cell><text:p>v1</text:p></table:table-cell><table:table-cell><text:p>v2</text:p></table:table-cell></table:table-row></table:table>'
            . '</office:text></office:body></office:document-content>',
    ]);
}

function makeEpub(string $path): void
{
    zipFile($path, [
        'mimetype' => 'application/epub+zip',
        'META-INF/container.xml' => '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        'OEBPS/content.opf' => '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Book</dc:title></metadata><manifest><item id="c1" href="chap1.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="c1"/></spine></package>',
        'OEBPS/chap1.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><body><h1>EPUB Head</h1><p>EPUB body text.</p></body></html>',
    ]);
}

/**
 * @return array<string,string> format => path
 */
function fixtures(string $tmp): array
{
    $files = [];

    $files['pdf'] = $tmp . '/sample.pdf';
    makePdf($files['pdf']);

    $files['docx'] = $tmp . '/sample.docx';

    if (!is_file($files['docx'])) {
        makeDocx($files['docx']);
    }

    $files['pptx'] = $tmp . '/sample.pptx';

    if (!is_file($files['pptx'])) {
        makePptx($files['pptx']);
    }

    $files['xlsx'] = $tmp . '/sample.xlsx';

    if (!is_file($files['xlsx'])) {
        makeXlsx($files['xlsx']);
    }

    $files['odt'] = $tmp . '/sample.odt';

    if (!is_file($files['odt'])) {
        makeOdt($files['odt']);
    }

    $files['epub'] = $tmp . '/sample.epub';
    makeEpub($files['epub']);

    $files['html'] = $tmp . '/sample.html';
    file_put_contents($files['html'], '<html><body><h1>HTML Head</h1><p>HTML paragraph.</p><table><tr><th>H1</th><th>H2</th></tr><tr><td>v1</td><td>v2</td></tr></table></body></html>');

    $files['md'] = $tmp . '/sample.md';
    file_put_contents($files['md'], "# MD Head\n\nMD paragraph body.\n\n| H1 | H2 |\n|---|---|\n| v1 | v2 |\n");

    $files['adoc'] = $tmp . '/sample.adoc';
    file_put_contents($files['adoc'], "= AsciiDoc Head\n\nAsciiDoc paragraph body.\n\n|===\n| H1 | H2\n| v1 | v2\n|===\n");

    $files['csv'] = $tmp . '/sample.csv';
    file_put_contents($files['csv'], "Name,Qty\nalpha,1\nbeta,2\n");

    $files['vtt'] = $tmp . '/sample.vtt';
    file_put_contents($files['vtt'], "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nVTT caption text.\n");

    $files['jats'] = $tmp . '/sample.xml';
    file_put_contents($files['jats'], '<?xml version="1.0"?><article><front><article-title>JATS Title</article-title></front><body><sec><title>Sec</title><p>JATS paragraph body.</p></sec></body></article>');

    $files['txt'] = $tmp . '/sample.txt';
    file_put_contents($files['txt'], "TXT first paragraph.\n\nTXT second paragraph.\n");

    $files['rtf'] = $tmp . '/sample.rtf';
    file_put_contents($files['rtf'], "{\\rtf1\\ansi RTF Title\\par RTF paragraph body.\\par}");

    $files['eml'] = $tmp . '/sample.eml';
    file_put_contents($files['eml'], "Subject: EML Subject\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nEML body paragraph.\r\n");

    $files['json'] = $tmp . '/sample.json';
    $doc = new DoclingDocument('json-source');
    $doc->addText('JSON Title', TextItem::LABEL_TITLE, 1);
    $doc->addText('JSON paragraph body.', TextItem::LABEL_PARAGRAPH, 0);
    $doc->saveJson($files['json']);

    if (function_exists('imagecreatetruecolor')) {
        $files['png'] = $tmp . '/sample.png';
        $image = imagecreatetruecolor(400, 120);
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);
        imagestring($image, 5, 20, 50, 'Hello OCR', $black);
        imagepng($image, $files['png']);
        imagedestroy($image);
    }

    return $files;
}

/**
 * @param array<string,mixed> $data
 */
function refsOk(array $data): bool
{
    $refs = [];

    foreach (['texts', 'tables', 'pictures', 'groups', 'tracks', 'key_value_items', 'form_items', 'furniture'] as $collection) {
        foreach (($data[$collection] ?? []) as $item) {
            if (is_array($item) && isset($item['self_ref'])) {
                $refs[$item['self_ref']] = true;
            }
        }
    }

    foreach (($data['body']['children'] ?? []) as $child) {
        if (!isset($child['$ref']) || !isset($refs[$child['$ref']])) {
            return false;
        }
    }

    return ($data['schema_name'] ?? null) === 'DoclingDocument';
}

/**
 * @return list<string>
 */
function tokens(string $text): array
{
    $text = mb_strtolower($text);
    $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
    $parts = preg_split('/\s+/u', trim($text)) ?: [];

    return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
}

function dice(array $a, array $b): float
{
    if ($a === [] && $b === []) {
        return 1.0;
    }

    $countA = array_count_values($a);
    $countB = array_count_values($b);
    $shared = 0;

    foreach ($countA as $token => $count) {
        if (isset($countB[$token])) {
            $shared += min($count, $countB[$token]);
        }
    }

    return 2 * $shared / (count($a) + count($b));
}

echo "docling-php all-formats correctness + structural parity\n";
echo str_repeat('-', 96) . "\n";

$python = is_file($root . '/.venv/bin/python') ? $root . '/.venv/bin/python' : 'python3';

// Prefer valid OOXML fixtures generated with python-docx/pptx/openpyxl, so the
// Python side can parse exactly the same bytes the PHP side converts.
$generator = [$python, __DIR__ . '/all_formats_python.py', '--generate', $tmp];
$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$pipes = [];
$process = @proc_open($generator, $descriptors, $pipes, $root);

if (is_resource($process)) {
    $generated = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $decodedGenerated = json_decode($generated, true);

    if (is_array($decodedGenerated) && isset($decodedGenerated['created'])) {
        echo 'generated valid fixtures: ' . implode(', ', $decodedGenerated['created']) . "\n";
    }
}

$files = fixtures($tmp);
$options = ConvertOptions::make()->withOcr(false)->withExtra(['keep_furniture' => true]);
$expectedTables = ['docx', 'pptx', 'xlsx', 'odt', 'html', 'md', 'csv'];
$skipFormats = ['png' => 'needs OCR model', 'audio' => 'needs whisper', 'doc' => 'needs antiword'];

$php = [];

foreach ($files as $format => $path) {
    try {
        $document = Converter::make($options)->convert($path);
        $array = $document->toArray();

        $php[$format] = [
            'ok' => !$document->isEmpty(),
            'struct' => refsOk($array),
            'texts' => count($array['texts'] ?? []),
            'tables' => count($array['tables'] ?? []),
            'markdown' => $document->markdown(),
            'error' => null,
        ];

        check(!$document->isEmpty(), "php {$format}: produced content");
        check(refsOk($array), "php {$format}: structure refs resolve");

        if (in_array($format, $expectedTables, true)) {
            check(count($array['tables'] ?? []) >= 1, "php {$format}: expected a table");
        }
    } catch (\Throwable $exception) {
        $php[$format] = ['ok' => false, 'struct' => false, 'texts' => 0, 'tables' => 0, 'markdown' => '', 'error' => $exception->getMessage()];

        if (isset($skipFormats[$format])) {
            echo "  (skip php {$format}: {$skipFormats[$format]})\n";
        } else {
            check(false, "php {$format}: " . $exception->getMessage());
        }
    }
}

$pythonResults = [];
$pythonAvailable = false;

if (count($files) > 0) {
    $command = array_merge([$python, __DIR__ . '/all_formats_python.py'], array_values($files));
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $process = @proc_open($command, $descriptors, $pipes, $root);

    if (is_resource($process)) {
        $stdout = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $decoded = json_decode($stdout, true);

        if (is_array($decoded) && !isset($decoded['error']) && isset($decoded['documents'])) {
            $pythonResults = $decoded['documents'];
            $pythonAvailable = true;
        }
    }
}

printf("%-8s %-6s %-8s %-8s %-6s %-6s %s\n", 'format', 'php', 'struct', 'python', 'dice', 'struct', 'note');
echo str_repeat('-', 96) . "\n";

$parityFailures = 0;

foreach ($files as $format => $path) {
    $phpResult = $php[$format] ?? ['ok' => false, 'struct' => false, 'texts' => 0, 'tables' => 0, 'markdown' => '', 'error' => 'missing'];
    $py = $pythonResults[$path] ?? null;
    $pyStatus = 'skip';
    $pyStruct = '-';
    $dice = null;
    $note = $phpResult['error'] ?? '';
    $expectedSkip = isset($skipFormats[$format]) && !$phpResult['ok'];

    if ($expectedSkip) {
        $note = $skipFormats[$format];
    } elseif ($py !== null) {
        if (isset($py['error'])) {
            $pyStatus = 'error';
            $note = $note !== '' ? $note : substr((string) $py['error'], 0, 60);
        } else {
            $pyStatus = 'ok';
            $pyStruct = !empty($py['structure']['refs_ok']) ? 'ok' : 'BAD';

            if ($phpResult['ok']) {
                $dice = dice(tokens($phpResult['markdown']), tokens((string) ($py['md'] ?? '')));

                if ($dice < 0.90) {
                    $parityFailures++;
                    $note = 'content differs';
                }

                if ($pyStruct !== 'ok') {
                    $parityFailures++;
                    $note = 'python structure invalid';
                }
            }

            $pyStructure = $py['structure'] ?? [];

            foreach (['texts', 'tables', 'pictures'] as $collection) {
                if ((int) ($pyStructure[$collection] ?? 0) > 0) {
                    $phpCount = $collection === 'texts' ? $phpResult['texts'] : $phpResult['tables'];
                    $phpCount = $collection === 'pictures' ? 0 : $phpCount;

                    if ($collection !== 'pictures' && $phpCount <= 0) {
                        $parityFailures++;
                        $note = 'missing ' . $collection;
                    }
                }
            }
        }
    }

    printf(
        "%-8s %-6s %-8s %-8s %-6s %-6s %s\n",
        $format,
        $phpResult['ok'] ? 'ok' : 'FAIL',
        $phpResult['struct'] ? 'ok' : 'BAD',
        $pyStatus,
        $dice === null ? '-' : number_format($dice, 3),
        $pyStruct,
        $note
    );
}

echo str_repeat('-', 96) . "\n";

if (!$pythonAvailable) {
    echo "Python docling unavailable: only PHP structure was checked.\n";
}

printf("parity failures: %d, php failures: %d\n", $parityFailures, $failures);
$ok = $failures === 0 && $parityFailures === 0;
echo $ok ? "ALL FORMATS PASSED\n" : "ALL FORMATS FAILED\n";

exit($ok ? 0 : 1);
