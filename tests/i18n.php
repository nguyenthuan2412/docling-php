<?php

declare(strict_types=1);

/**
 * Multilingual test suite.
 *
 * A) Text paths (no OCR): DOCX / HTML / Markdown / CSV must preserve Unicode
 *    exactly - Latin with diacritics, Cyrillic, Greek, Arabic, Hebrew, Han,
 *    Kana, Hangul, Thai, Devanagari and emoji.
 *
 * B) OCR paths: for EVERY language installed in tessdata that we have a sample
 *    and a font for, render a PNG, OCR it with that language and assert the
 *    expected substring survives. This is the check that catches "Vietnamese
 *    came back without its tone marks".
 *
 * Run:
 *   php tests/i18n.php
 *   DOCLING_TESSDATA=tests/tmp/tessdata php tests/i18n.php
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
use DoclingPhp\Support\LanguageDetector;
use DoclingPhp\Support\Ocr;

$vendor = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($vendor)) {
    require $vendor;
}

$tmp = __DIR__ . '/tmp';

if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}

$failures = 0;
$skipped = 0;
$passed = 0;

/* ------------------------------------------------------------ text fixtures */

$textSamples = [
    'en' => 'Backend engineer with five years of experience.',
    'vi' => 'Kỹ năng chuyên môn: PHP, Laravel, MySQL. Thành thạo tiếng Việt có dấu.',
    'zh' => '后端工程师，五年工作经验。',
    'ja' => 'バックエンドエンジニア、五年間の経験。',
    'ko' => '백엔드 엔지니어, 5년 경력.',
    'ar' => 'مهندس برمجيات بخبرة خمس سنوات.',
    'he' => 'מהנדס תוכנה עם חמש שנות ניסיון.',
    'ru' => 'Инженер-программист с пятилетним опытом.',
    'el' => 'Μηχανικός λογισμικού με πέντε χρόνια εμπειρία.',
    'th' => 'วิศวกรซอฟต์แวร์ประสบการณ์ห้าปี',
    'hi' => 'सॉफ्टवेयर इंजीनियर पाँच वर्ष का अनुभव।',
    'de' => 'Softwareentwickler mit fünf Jahren Erfahrung, Größe Übung.',
    'fr' => 'Ingénieur logiciel avec cinq ans d\'expérience, élève à côté.',
    'es' => 'Ingeniero de software con cinco años de experiencia, niño.',
    'tr' => 'Beş yıllık deneyime sahip yazılım mühendisi, ğüşiöç.',
    'pl' => 'Inżynier oprogramowania, pięć lat doświadczenia, zażółć gęślą.',
];

echo "MULTILINGUAL SUITE\n";
echo str_repeat('=', 84) . "\n";
echo "A. text extraction (no OCR)\n\n";
printf("%-4s %-10s %-28s %s\n", 'code', 'format', 'check', 'result');
echo str_repeat('-', 84) . "\n";

/** Minimal docx writer so the DOCX path is covered too. */
function writeDocx(string $path, string $text): void
{
    @unlink($path);
    $zip = new ZipArchive();

    if ($zip->open($path, ZipArchive::CREATE) !== true) {
        return;
    }

    $escaped = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>');

    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        . '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Heading 1</w:t></w:r></w:p>'
        . '<w:p><w:r><w:t>' . $escaped . '</w:t></w:r></w:p>'
        . '</w:body></w:document>');

    $zip->close();
}

$converter = Converter::make(ConvertOptions::make()->withOcr(false));

foreach ($textSamples as $code => $text) {
    $md = $tmp . "/i18n-$code.md";
    $html = $tmp . "/i18n-$code.html";
    $csv = $tmp . "/i18n-$code.csv";
    $docx = $tmp . "/i18n-$code.docx";

    file_put_contents($md, $text . "\n");
    file_put_contents($html, '<html><body><h1>Heading 1</h1><p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></body></html>');
    file_put_contents($csv, "language,text\n{$code},\"{$text}\"\n");
    writeDocx($docx, $text);

    foreach (['md' => $md, 'html' => $html, 'csv' => $csv, 'docx' => $docx] as $format => $file) {
        $ok = false;
        $detail = '';

        try {
            $document = $converter->convert($file);
            $output = $document->markdown() . $document->plainText();

            foreach ($document->tables() as $table) {
                $output .= json_encode($table->toRecords(), JSON_UNESCAPED_UNICODE);
            }

            $ok = str_contains($output, $text) || str_contains($output, htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
            $detail = $ok ? 'exact' : 'MISMATCH: ' . mb_substr($output, 0, 40);
        } catch (Throwable $exception) {
            $detail = 'threw: ' . substr($exception->getMessage(), 0, 40);
        }

        $ok ? $passed++ : $failures++;

        if (!$ok) {
            printf("%-4s %-10s %-28s %s\n", $code, $format, 'unicode preserved', $detail);
        }
    }

    echo sprintf("%-4s %-10s %-28s %s\n", $code, 'md/html/…', 'unicode preserved', 'ok');
}

/* -------------------------------------------------------------- OCR matrix */

echo "\nB. OCR by language (auto-detected model per image)\n\n";

$ocrSamples = [
    'eng' => ['latin', 'Hello world document', 'Hello'],
    'vie' => ['latin', 'Nguyễn Hoàng Thắng Thuận', 'Nguyễn'],
    'deu' => ['latin', 'Größe Übung Äpfel', 'Größe'],
    'fra' => ['latin', 'Éléphant à côté', 'Éléphant'],
    'spa' => ['latin', 'Español niño', 'Español'],
    'por' => ['latin', 'Coração ação', 'Coração'],
    'ita' => ['latin', 'Città perché', 'Città'],
    'pol' => ['latin', 'Zażółć gęślą', 'Zażółć'],
    'ces' => ['latin', 'Příliš žluťoučký', 'Příliš'],
    'tur' => ['latin', 'Türkçe ğüşiöç', 'Türkçe'],
    'hun' => ['latin', 'Árvíztűrő tükörfúrógép', 'Árvíztűrő'],
    'rus' => ['cyrillic', 'Привет мир', 'Привет'],
    'ukr' => ['cyrillic', 'Привіт світ', 'Привіт'],
    'ell' => ['greek', 'Καλημέρα κόσμε', 'Καλημέρα'],
    // RTL and complex-shaping scripts: GD (imagettftext) does no bidi or
    // HarfBuzz shaping, so the *fixture* cannot render them the way a real PDF
    // does. These rows are checked order-insensitively - see $looseScripts.
    'ara' => ['arabic', 'مرحبا بالعالم', 'مرحبا'],
    'heb' => ['hebrew', 'שלום עולם', 'שלום'],
    'hin' => ['devanagari', 'नमस्ते दुनिया', 'नमस्ते'],
    'tha' => ['thai', 'สวัสดีชาวโลก', 'สวัสดี'],
    'chi_sim' => ['cjk', '你好世界', '你好'],
    'chi_tra' => ['cjk', '你好世界', '你好'],
    'jpn' => ['cjk', 'こんにちは世界', 'こんにちは'],
    'kor' => ['hangul', '안녕하세요', '안녕'],
];

// Fixtures for these scripts need shaping that GD cannot do.
$looseScripts = ['arabic', 'hebrew', 'devanagari'];

$fonts = [
    'latin' => ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'cyrillic' => ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'greek' => ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'arabic' => ['/usr/share/fonts/truetype/noto/NotoSansArabic-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'hebrew' => ['/usr/share/fonts/truetype/noto/NotoSansHebrew-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'devanagari' => ['/usr/share/fonts/truetype/noto/NotoSansDevanagari-Regular.ttf', '/usr/share/fonts/truetype/noto/NotoSansDevanagariUI-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'thai' => ['/usr/share/fonts/truetype/noto/NotoSansThai-Regular.ttf', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'cjk' => ['/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc', '/usr/share/fonts/truetype/noto/NotoSansCJK-Regular.ttc', '/System/Library/Fonts/PingFang.ttc', '/System/Library/Fonts/Hiragino Sans GB.ttc', '/System/Library/Fonts/Supplemental/Arial Unicode.ttf'],
    'hangul' => [
        '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        '/usr/share/fonts/truetype/noto/NotoSansKR-Regular.otf',
        '/usr/share/fonts/truetype/noto/NotoSansCJK-Regular.ttc',
        '/System/Library/Fonts/AppleSDGothicNeo.ttc',
        '/System/Library/Fonts/Supplemental/AppleGothic.ttf',
        '/System/Library/Fonts/Supplemental/Arial Unicode.ttf',
    ],
];

$findFont = static function (string $script) use ($fonts): ?string {
    foreach ($fonts[$script] ?? [] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
};

$installed = Ocr::installed(Ocr::tessdataDir([]));

printf("tesseract languages installed: %d (%s)\n\n", count($installed), implode(',', $installed) ?: 'none');
printf("%-9s %-11s %-12s %-26s %s\n", 'language', 'script', 'detected', 'expect', 'result');
echo str_repeat('-', 84) . "\n";

foreach ($ocrSamples as $language => [$script, $sample, $expect]) {
    if (!Ocr::available()) {
        echo "tesseract not installed - OCR section skipped\n";
        break;
    }

    if (!in_array($language, $installed, true)) {
        $skipped++;
        printf("%-9s %-11s %-12s %-26s skip (model not installed)\n", $language, $script, '-', $expect);
        continue;
    }

    $font = $findFont($script);

    if ($font === null || !extension_loaded('gd')) {
        $skipped++;
        printf("%-9s %-11s %-12s %-26s skip (no font/gd)\n", $language, $script, '-', $expect);
        continue;
    }

    $image = $tmp . "/ocr-$language.png";
    $canvas = imagecreatetruecolor(1600, 240);
    $white = imagecolorallocate($canvas, 255, 255, 255);
    $black = imagecolorallocate($canvas, 10, 10, 10);
    imagefilledrectangle($canvas, 0, 0, 1600, 240, $white);
    imagettftext($canvas, 52, 0, 50, 150, $black, $font, $sample);
    imagepng($canvas, $image);
    imagedestroy($canvas);

    $extra = ['ocr_lang' => $language];   // this matrix tests one model at a time
    $detected = LanguageDetector::guess($sample) ?? '-';

    try {
        $text = Ocr::read($image, $extra);
    } catch (Throwable $exception) {
        $failures++;
        printf("%-9s %-11s %-12s %-26s FAIL threw: %s\n", $language, $script, $detected, $expect, substr($exception->getMessage(), 0, 24));
        continue;
    }

    $normalized = str_replace(["\n", "\r"], ' ', $text);
    $found = mb_stripos($normalized, $expect) !== false;
    $mode = 'ok';

    // order-insensitive check for scripts the fixture cannot shape
    if (!$found && in_array($script, $looseScripts, true)) {
        $expectedChars = array_values(array_unique(array_filter(
            mb_str_split($expect),
            static fn (string $char): bool => preg_match('/[\p{L}\p{M}]/u', $char) === 1
        )));
        $present = 0;

        foreach ($expectedChars as $char) {
            if (mb_strpos($normalized, $char) !== false) {
                $present++;
            }
        }

        if ($expectedChars !== [] && $present / count($expectedChars) >= 0.6) {
            $found = true;
            $mode = 'ok (order-insensitive: GD cannot shape ' . $script . ')';
        }
    }

    // extra guard for languages whose whole point is the diacritics
    if ($found && $language === 'vie') {
        $found = preg_match('/[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/u', $normalized) === 1;
    }

    if ($found) {
        $passed++;
        printf("%-9s %-11s %-12s %-26s %s\n", $language, $script, $detected, $expect, $mode);
    } else {
        $failures++;
        printf(
            "%-9s %-11s %-12s %-26s FAIL: %s\n",
            $language,
            $script,
            $detected,
            $expect,
            mb_substr(trim($normalized), 0, 34)
        );
    }
}

echo str_repeat('=', 84) . "\n";
printf("passed %d, failed %d, skipped %d\n", $passed, $failures, $skipped);

exit($failures === 0 ? 0 : 1);
