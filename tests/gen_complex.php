<?php

declare(strict_types=1);

/**
 * Generates hard fixtures: multi-column PDFs, table-heavy PDFs, a "scanned"
 * PDF with an embedded raster page, a dense image, and a large mixed PDF.
 *
 * Run: php tests/gen_complex.php
 */

$dir = __DIR__ . '/tmp';

if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

/**
 * Tiny PDF writer: pages are arrays of drawing ops.
 *
 * ops: ['text', x, y, size, 'bold'|'regular', string]
 *      ['line', x1, y1, x2, y2]
 *      ['rect', x, y, w, h]
 *      ['image', x, y, w, h, jpegPath]
 */
function buildPdf(string $path, array $pages): void
{
    $objects = [];
    $kids = [];
    $next = 4;
    $images = [];
    $imageObject = 10_000;

    foreach ($pages as $pageIndex => $ops) {
        $pageObject = $next++;
        $contentObject = $next++;
        $kids[] = $pageObject . ' 0 R';

        $content = '';

        foreach ($ops as $op) {
            switch ($op[0]) {
                case 'text':
                    [, $x, $y, $size, $weight, $text] = $op;
                    $font = $weight === 'bold' ? '/F2' : '/F1';
                    $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
                    $content .= sprintf("BT %s %s Tf 1 0 0 1 %s %s Tm (%s) Tj ET\n", $font, $size, $x, $y, $escaped);
                    break;

                case 'line':
                    [, $x1, $y1, $x2, $y2] = $op;
                    $content .= sprintf("0.6 w %s %s m %s %s l S\n", $x1, $y1, $x2, $y2);
                    break;

                case 'rect':
                    [, $x, $y, $w, $h] = $op;
                    $content .= sprintf("0.6 w %s %s %s %s re S\n", $x, $y, $w, $h);
                    break;

                case 'image':
                    [, $x, $y, $w, $h, $file] = $op;
                    $key = 'Im' . count($images);

                    if (!isset($images[$key])) {
                        $images[$key] = [
                            'object' => $imageObject++,
                            'file' => $file,
                            'size' => getimagesize($file) ?: [0, 0],
                        ];
                    }

                    $content .= sprintf("q %s 0 0 %s %s %s cm /%s Do Q\n", $w, $h, $x, $y, $key);
                    break;
            }
        }

        $resources = '<< /Font << /F1 3 0 R /F2 2 0 R >>';

        if ($ops !== [] && str_contains($content, ' Do')) {
            $resources .= ' /XObject <<';

            foreach ($images as $key => $image) {
                $resources .= ' /' . $key . ' ' . $image['object'] . ' 0 R';
            }

            $resources .= ' >>';
        }

        $resources .= ' >>';

        $objects[$pageObject] = '<< /Type /Page /Parent ' . ($pages === [] ? 0 : 1) . ' 0 R /MediaBox [0 0 612 792] '
            . '/Resources ' . $resources . ' /Contents ' . $contentObject . ' 0 R >>';

        $objects[$contentObject] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . 'endstream';
    }

    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

    // /Pages must be a distinct object from the bold font: renumber.
    $pageTreeObject = $imageObject++;
    $objects[$pageTreeObject] = '<< /Type /Pages /Kids [ ' . implode(' ', $kids) . ' ] /Count ' . count($pages) . ' >>';
    $objects[1] = '<< /Type /Catalog /Pages ' . $pageTreeObject . ' 0 R >>';

    foreach ($objects as $number => $body) {
        if (str_contains($body, '/Parent 1 0 R')) {
            $objects[$number] = str_replace('/Parent 1 0 R', '/Parent ' . $pageTreeObject . ' 0 R', $body);
        }
    }

    foreach ($images as $image) {
        $data = (string) file_get_contents($image['file']);
        [$width, $height] = $image['size'];
        $objects[$image['object']] = '<< /Type /XObject /Subtype /Image /Width ' . $width . ' /Height ' . $height
            . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($data)
            . " >>\nstream\n" . $data . "\nendstream";
    }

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

function lorem(int $index): string
{
    $sentences = [
        'Layout analysis must recover reading order from geometry alone.',
        'A two column page reads top to bottom, left to right per column.',
        'Table cells are separated by large horizontal gaps.',
        'Headings are detected by comparing font size with the body size.',
        'Footnotes are smaller and sit at the bottom of the page.',
        'Wide elements spanning both columns interrupt the column flow.',
    ];

    return $sentences[$index % count($sentences)];
}

/* ---------------------------------------------------------------- 2 columns */

$twoColumn = [];

for ($page = 1; $page <= 3; $page++) {
    $ops = [];
    $ops[] = ['text', 72, 740, 22, 'bold', 'Annual Report ' . $page];

    $y = 700;

    // Column width is ~230pt, so lines must stay short. A real two column page
    // has ~45 character lines that never cross the gutter at x = 310.
    for ($i = 0; $i < 20; $i++) {
        $ops[] = ['text', 72, $y, 10, 'regular', 'Left column line ' . ($i + 1) . ' alpha beta'];
        $y -= 14;
    }

    $y = 700;

    for ($i = 0; $i < 20; $i++) {
        $ops[] = ['text', 320, $y, 10, 'regular', 'Right column line ' . ($i + 1) . ' gamma delta'];
        $y -= 14;
    }

    // Genuinely spanning: long enough to cross the gutter at x = 310, placed
    // below the column block so it cannot share a baseline with a column line.
    $ops[] = ['text', 72, 400, 13, 'bold', 'Section spanning both columns - this heading crosses the gutter on page ' . $page];

    $twoColumn[] = $ops;
}

buildPdf($dir . '/complex-two-column.pdf', $twoColumn);

/* ------------------------------------------------------------------- tables */

$tablePages = [];

for ($page = 1; $page <= 2; $page++) {
    $ops = [];
    $ops[] = ['text', 72, 740, 18, 'bold', 'Inventory sheet ' . $page];

    $headers = [[72, 'Product'], [230, 'Units'], [330, 'Unit price'], [470, 'Status']];
    $y = 700;

    foreach ($headers as [$x, $label]) {
        $ops[] = ['text', $x, $y, 10, 'bold', $label];
    }

    $ops[] = ['line', 72, $y + 12, 540, $y + 12];
    $y -= 18;

    for ($row = 1; $row <= 22; $row++) {
        $ops[] = ['text', 72, $y, 10, 'regular', 'Widget-' . $row];
        $ops[] = ['text', 230, $y, 10, 'regular', (string) (10 * $row)];
        $ops[] = ['text', 330, $y, 10, 'regular', number_format(2.5 * $row, 2)];
        $ops[] = ['text', 470, $y, 10, 'regular', $row % 3 === 0 ? 'Backordered' : 'In stock'];
        $y -= 16;
    }

    $tablePages[] = $ops;
}

buildPdf($dir . '/complex-tables.pdf', $tablePages);

/* ---------------------------------------------------------------- rasterised */

function makeScanImage(string $path): void
{
    if (!extension_loaded('gd')) {
        return;
    }

    $image = imagecreatetruecolor(1000, 1300);
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 20, 20, 20);
    $grey = imagecolorallocate($image, 120, 120, 120);
    imagefilledrectangle($image, 0, 0, 1000, 1300, $white);

    $y = 90;

    for ($line = 0; $line < 40; $line++) {
        $text = $line % 8 === 0 ? 'HEADING ' . intdiv($line, 8) : 'Scanned paragraph line ' . $line . ' with some words';
        imagestring($image, $line % 8 === 0 ? 5 : 3, 70, $y, $text, $line % 8 === 0 ? $black : $grey);
        $y += $line % 8 === 0 ? 46 : 28;
    }

    for ($row = 0; $row <= 8; $row++) {
        imageline($image, 70, 1000 + $row * 34, 900, 1000 + $row * 34, $black);
    }

    for ($col = 0; $col <= 4; $col++) {
        imageline($image, 70 + $col * 207, 1000, 70 + $col * 207, 1272, $black);
    }

    imagejpeg($image, $path, 92);
    imagedestroy($image);
}

$scanJpeg = $dir . '/complex-scan-page.jpg';
makeScanImage($scanJpeg);

buildPdf($dir . '/complex-scanned.pdf', [
    [
        ['image', 0, 0, 612, 792, $scanJpeg],
    ],
    [
        ['image', 0, 0, 612, 792, $scanJpeg],
    ],
]);

/* --------------------------------------------------------------- dense image */

if (extension_loaded('gd')) {
    $image = imagecreatetruecolor(1400, 1800);
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagefilledrectangle($image, 0, 0, 1400, 1800, $white);

    $y = 100;

    for ($line = 0; $line < 48; $line++) {
        imagestring($image, $line % 10 === 0 ? 5 : 3, 90, $y, 'Dense image line ' . $line . ' text for OCR benchmarking', $black);
        $y += $line % 10 === 0 ? 52 : 32;
    }

    for ($row = 0; $row <= 12; $row++) {
        imageline($image, 90, 1500 + $row * 20, 1300, 1500 + $row * 20, $black);
    }

    for ($col = 0; $col <= 6; $col++) {
        imageline($image, 90 + $col * 200, 1500, 90 + $col * 200, 1740, $black);
    }

    imagepng($image, $dir . '/complex-image.png');
    imagedestroy($image);
}

/* ---------------------------------------------------------------- large mixed */

$large = [];

for ($page = 1; $page <= 500; $page++) {
    $ops = [];
    $ops[] = ['text', 72, 750, 18, 'bold', 'Chapter ' . $page . ' — Document pipeline'];

    $y = 715;

    for ($line = 0; $line < 32; $line++) {
        $size = $line === 8 ? 13 : 10;
        $weight = $line === 8 ? 'bold' : 'regular';

        if ($page % 5 === 0 && $line > 12 && $line < 30) {
            // two-column region
            $column = $line % 2;
            $ops[] = ['text', $column === 0 ? 72 : 320, $y, $size, $weight, 'Column ' . $column . ' line ' . $line . ': ' . lorem($line)];
        } else {
            $ops[] = ['text', 72, $y, $size, $weight, 'Body line ' . $line . ' of chapter ' . $page . '. ' . lorem($line + $page)];
        }

        $y -= 20;
    }

    $large[] = $ops;
}

buildPdf($dir . '/complex-large.pdf', $large);

// 40 page slice: keeps the python comparison run bounded
buildPdf($dir . '/complex-40p.pdf', array_slice($large, 0, 40));

printf(
    "generated: two-column %s, tables %s, scanned %s, image %s, large %s\n",
    round(filesize($dir . '/complex-two-column.pdf') / 1024) . 'KB',
    round(filesize($dir . '/complex-tables.pdf') / 1024) . 'KB',
    round(filesize($dir . '/complex-scanned.pdf') / 1024) . 'KB',
    is_file($dir . '/complex-image.png') ? round(filesize($dir . '/complex-image.png') / 1024) . 'KB' : 'n/a (gd missing)',
    round(filesize($dir . '/complex-large.pdf') / 1024) . 'KB'
);
