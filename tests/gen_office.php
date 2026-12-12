<?php

declare(strict_types=1);

/**
 * Generates minimal but spec-valid PPTX and XLSX fixtures (no extension
 * dependency beyond ext-zip, used only on the machine that *builds* fixtures).
 *
 * Run: php tests/gen_office.php
 */

$dir = __DIR__ . '/tmp';

if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

/* --------------------------------------------------------------------- pptx */

$pptx = $dir . '/sample.pptx';
@unlink($pptx);

$zip = new ZipArchive();

if ($zip->open($pptx, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "cannot create $pptx\n");
    exit(1);
}

$zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/><Override PartName="/ppt/slides/slide1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/><Override PartName="/ppt/slides/slide2.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/></Types>
XML);

$zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/></Relationships>
XML);

$zip->addFromString('ppt/presentation.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><p:sldIdLst><p:sldId id="256" r:id="rId1"/><p:sldId id="257" r:id="rId2"/></p:sldIdLst></p:presentation>
XML);

$slide = static function (string $title, string $body, string $tableRows): string {
    return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:bodyPr/><a:p><a:r><a:t>{$title}</a:t></a:r></a:p></p:txBody></p:sp><p:sp><p:txBody><a:bodyPr/><a:p><a:r><a:t>{$body}</a:t></a:r></a:p></p:txBody></p:sp><p:graphicFrame><a:graphic><a:graphicData><a:tbl>{$tableRows}</a:tbl></a:graphicData></a:graphic></p:graphicFrame></p:spTree></p:cSld></p:sld>
XML;
};

$row = static function (string $a, string $b): string {
    return '<a:tr><a:tc><a:txBody><a:p><a:r><a:t>' . $a . '</a:t></a:r></a:p></a:txBody></a:tc>'
        . '<a:tc><a:txBody><a:p><a:r><a:t>' . $b . '</a:t></a:r></a:p></a:txBody></a:tc></a:tr>';
};

$zip->addFromString('ppt/slides/slide1.xml', $slide(
    'Quarterly Results',
    'Revenue grew in every region.',
    $row('Region', 'Revenue') . $row('EMEA', '1.2M')
));

$zip->addFromString('ppt/slides/slide2.xml', $slide(
    'Outlook',
    'We expect continued growth next quarter.',
    $row('Quarter', 'Forecast') . $row('Q1', '1.5M')
));

$zip->close();

/* --------------------------------------------------------------------- xlsx */

$xlsx = $dir . '/sample.xlsx';
@unlink($xlsx);

$zip = new ZipArchive();

if ($zip->open($xlsx, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "cannot create $xlsx\n");
    exit(1);
}

$zip->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>
XML);

$zip->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>
XML);

$zip->addFromString('xl/workbook.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Inventory" sheetId="1" r:id="rId1"/></sheets></workbook>
XML);

$zip->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>
XML);

$zip->addFromString('xl/sharedStrings.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="6" uniqueCount="6"><si><t>Product</t></si><si><t>Units</t></si><si><t>Price</t></si><si><t>Widget</t></si><si><t>Gadget</t></si><si><t>Note</t></si></sst>
XML);

$zip->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row><row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2"><v>10</v></c><c r="C2"><v>2.5</v></c></row><row r="3"><c r="A3" t="s"><v>4</v></c><c r="B3"><v>20</v></c><c r="C3"><v>4.75</v></c></row><row r="5"><c r="A5" t="s"><v>5</v></c><c r="B5" t="inlineStr"><is><t>inline value</t></is></c></row></sheetData></worksheet>
XML);

$zip->close();

printf(
    "generated: %s (%d KB), %s (%d KB)\n",
    basename($pptx),
    (int) round(filesize($pptx) / 1024),
    basename($xlsx),
    (int) round(filesize($xlsx) / 1024)
);
