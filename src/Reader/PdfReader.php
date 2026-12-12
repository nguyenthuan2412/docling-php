<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Layout\LayoutAnalyzer;
use DoclingPhp\Layout\Line;
use DoclingPhp\Support\AsyncExec;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Ocr;
use DoclingPhp\Support\Parallel;
use DoclingPhp\Support\Process;

/**
 * PDF reader.
 *
 * Backend order:
 *   1. pdftohtml -xml     -> line text + bbox + font size (best quality, C speed)
 *   2. pdftotext -layout  -> plain text fallback
 *   3. smalot/pdfparser   -> pure PHP, always available (a composer requirement),
 *                            still feeds the layout analyzer via text matrices
 *   4. pdftoppm+tesseract -> OCR for scanned pages (opt-in via ConvertOptions::ocr)
 *
 * Backends 1-2 are optional accelerators; 3 guarantees PDF works with nothing
 * but `composer require`. Force it with DOCLING_PDF_BACKEND=pure.
 */
final class PdfReader implements ReaderInterface
{
    public function name(): string
    {
        return 'pdf';
    }

    public function supports(string $path): bool
    {
        return Mime::isPdf($path) || Mime::extension($path) === 'pdf';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        // DOCLING_PDF_BACKEND=pure forces the composer-only path (used by tests).
        $backend = strtolower((string) (getenv('DOCLING_PDF_BACKEND') ?: 'auto'));
        $pure = $backend === 'pure' || $backend === 'php';

        if (!$pure && Process::available('pdftohtml')) {
            $this->readWithPdfToHtml($real, $doc, $options);

            return;
        }

        if (!$pure && Process::available('pdftotext')) {
            $this->readWithPdfToText($real, $doc, $options);

            return;
        }

        // Zero-dependency path: smalot/pdfparser is a composer requirement, so
        // this always exists once the package is installed.
        if (class_exists(\Smalot\PdfParser\Parser::class)) {
            $this->readWithSmalot($real, $doc, $options);

            return;
        }

        throw new ConversionException(
            'No PDF backend. "smalot/pdfparser" should be installed by composer - run "composer install". '
            . 'For higher fidelity also install poppler ("apt install poppler-utils" / "brew install poppler").'
        );
    }

    private function readWithPdfToHtml(string $real, DoclingDocument $doc, ConvertOptions $options): void
    {
        $files = $this->extractChunks($real, $options);
        $analyzer = new LayoutAnalyzer($options);
        $parser = new PdfPageParser();

        /** @var array<int,array{ocr:bool,blocks:list<array<string,mixed>>}> $pages */
        $pages = [];

        try {
            foreach ($files as $file) {
                foreach ($parser->pages($file) as $page) {
                    $needsOcr = $page->textLength() < 20 && $options->ocr && $this->ocrAvailable();

                    $doc->addPage($page->number, $page->width, $page->height);

                    $pages[$page->number] = [
                        'ocr' => $needsOcr,
                        'blocks' => $needsOcr ? [] : $analyzer->analyze($page->lines, $page->width),
                    ];

                    $this->reportProgress($options, $page->number);

                    // release the page immediately - keeps RSS flat on long docs
                    unset($page);
                }
            }
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }

        if (!($options->extra['keep_furniture'] ?? false)) {
            $this->stripFurniture($pages, $doc);
        }

        $this->runOcr($pages, $real, $options);

        ksort($pages);
        $blocks = 0;

        foreach ($pages as $pageNumber => $page) {
            foreach ($page['blocks'] as $block) {
                $prov = $this->blockProv($block, $pageNumber);

                if (($block['type'] ?? '') === 'table') {
                    $doc->addTable($block['grid'], $block['captions'] ?? [], $pageNumber, $prov);
                } else {
                    $doc->addText(
                        (string) ($block['text'] ?? ''),
                        (string) ($block['label'] ?? TextItem::LABEL_PARAGRAPH),
                        (int) ($block['level'] ?? 0),
                        $pageNumber,
                        $prov
                    );
                }

                $blocks++;
            }
        }

        if ($options->imageExtraction) {
            $this->extractImages($real, $options, $doc);
        }

        if ($blocks === 0) {
            throw new ConversionException('PDF produced no extractable content (scanned document? enable OCR).');
        }
    }

    /**
     * @param array<string,mixed> $event
     */
    private function reportProgress(ConvertOptions $options, int $page): void
    {
        if (!is_callable($options->progress)) {
            return;
        }

        if (($options->progress)(['stage' => 'page', 'page' => $page]) === false) {
            throw new ConversionException('Conversion cancelled.');
        }
    }

    /**
     * Drop repeated short blocks at the top and bottom of pages (running
     * headers, footers, "Page N"). Positional + frequency based; opt out with
     * extra['keep_furniture'] = true. Removed text is kept in the furniture
     * collection for traceability.
     *
     * @param array<int,array{ocr:bool,blocks:list<array<string,mixed>>}> $pages
     */
    private function stripFurniture(array &$pages, DoclingDocument $doc): void
    {
        $count = count($pages);

        if ($count < 3) {
            return;
        }

        $threshold = max(2, (int) ceil($count / 2));
        $seen = [];

        foreach ($pages as $page) {
            $blocks = $page['blocks'];

            if (count($blocks) < 2) {
                continue;
            }

            foreach ([0, count($blocks) - 1] as $position) {
                $key = $this->furnitureKey($blocks[$position] ?? null);

                if ($key !== null) {
                    $seen[$key] = ($seen[$key] ?? 0) + 1;
                }
            }
        }

        $furniture = [];

        foreach ($seen as $key => $occurrences) {
            if ($occurrences >= $threshold) {
                $furniture[$key] = true;
            }
        }

        if ($furniture === []) {
            return;
        }

        foreach ($pages as $number => $page) {
            $blocks = $page['blocks'];

            if (count($blocks) < 2) {
                continue;
            }

            while ($blocks !== []) {
                $text = $this->furnitureText($blocks[0]);
                $key = $this->furnitureKey($blocks[0]);

                if ($text === null || $key === null || !isset($furniture[$key])) {
                    break;
                }

                $doc->addFurniture($text, $number);
                array_shift($blocks);
            }

            while ($blocks !== []) {
                $last = $blocks[count($blocks) - 1];
                $text = $this->furnitureText($last);
                $key = $this->furnitureKey($last);

                if ($text === null || $key === null || !isset($furniture[$key])) {
                    break;
                }

                $doc->addFurniture($text, $number);
                array_pop($blocks);
            }

            $pages[$number]['blocks'] = $blocks;
        }
    }

    /**
     * Normalised signature of a short text block; digits collapse so "Page 1"
     * and "Page 2" share a key.
     *
     * @param array<string,mixed>|null $block
     */
    private function furnitureKey($block): ?string
    {
        $text = $this->furnitureText($block);

        if ($text === null) {
            return null;
        }

        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return (string) preg_replace('/\d+/u', '#', mb_strtolower($text));
    }

    /**
     * @param array<string,mixed>|null $block
     */
    private function furnitureText($block): ?string
    {
        if (!is_array($block) || ($block['type'] ?? '') !== 'text') {
            return null;
        }

        $text = trim((string) ($block['text'] ?? ''));

        if ($text === '' || mb_strlen($text) > 120) {
            return null;
        }

        return $text;
    }

    /**
     * Provenance for a layout block: page, and - when the analyser produced
     * geometry - the bounding box plus a charspan over the item text.
     *
     * @param array<string,mixed> $block
     *
     * @return list<array<string,mixed>>
     */
    private function blockProv(array $block, int $page): array
    {
        $prov = ['page_no' => $page];
        $bbox = $block['bbox'] ?? null;

        if (is_array($bbox)) {
            $prov['bbox'] = $bbox;
            $prov['charspan'] = [0, mb_strlen((string) ($block['text'] ?? ''))];
        }

        return [$prov];
    }

    /**
     * OCR every page that has no usable text layer, in parallel.
     *
     * OCR is 100-1000x more expensive than text extraction (one tesseract
     * process per page), so this is where workers actually pay off. Results
     * are collected into the page map, which is emitted in page order by the
     * caller.
     *
     * @param array<int,array{ocr:bool,blocks:list<array<string,mixed>>}> $pages
     */
    private function runOcr(array &$pages, string $real, ConvertOptions $options): void
    {
        $targets = [];

        foreach ($pages as $pageNumber => $page) {
            if ($page['ocr']) {
                $targets[] = $pageNumber;
            }
        }

        if ($targets === []) {
            return;
        }

        $pdftoppm = Process::which('pdftoppm');
        $tesseract = Process::which('tesseract');

        if ($pdftoppm === null || $tesseract === null) {
            return;
        }

        // Detect the language once from the first OCR page, then reuse it for
        // every page (avoids a probe per page).
        $language = 'eng';

        try {
            $probePrefix = (string) tempnam(sys_get_temp_dir(), 'docling-probe-');
            @unlink($probePrefix);

            Process::run([
                $pdftoppm, '-f', (string) $targets[0], '-l', (string) $targets[0],
                '-r', '200', '-gray', '-png', '-singlefile', $real, $probePrefix,
            ], null, $options->timeout);

            if (is_file($probePrefix . '.png')) {
                $language = Ocr::languageForImage($probePrefix . '.png', $options->extra, $options->timeout);
                @unlink($probePrefix . '.png');
            }
        } catch (ConversionException) {
            // keep the default language
        }

        $jobs = [];

        foreach ($targets as $pageNumber) {
            $target = tempnam(sys_get_temp_dir(), 'docling-ocr-txt-');
            $prefix = tempnam(sys_get_temp_dir(), 'docling-ocr-');

            if ($target === false || $prefix === false) {
                continue;
            }

            @unlink($prefix);

            $jobs[] = [
                'page' => $pageNumber,
                'file' => $target,
                'cleanup' => [$prefix . '.png'],
                'timeout' => $options->timeout,
                // rasterise the page, then OCR it - one shell-free step each
                'pre' => [
                    $pdftoppm, '-f', (string) $pageNumber, '-l', (string) $pageNumber,
                    '-r', '200', '-gray', '-png', '-singlefile', $real, $prefix,
                ],
                'argv' => Ocr::command($prefix . '.png', $language, $options->extra),
            ];
        }

        // OCR is expensive enough to parallelise by default (opt out with workers = 1).
        $workers = $options->workers > 0 ? $options->workers : 4;

        AsyncExec::runToFiles($jobs, $workers, $options->parallel);

        foreach ($jobs as $job) {
            $text = is_file($job['file']) ? (string) file_get_contents($job['file']) : '';
            @unlink($job['file']);

            foreach ($job['cleanup'] as $path) {
                @unlink($path);
            }

            $blocks = [];

            foreach ($this->paragraphs($text) as $paragraph) {
                $blocks[] = ['type' => 'text', 'label' => TextItem::LABEL_PARAGRAPH, 'text' => $paragraph];
            }

            $pages[$job['page']]['blocks'] = $blocks;
        }
    }

    /**
     * Runs pdftohtml over one or more page ranges.
     *
     * With workers > 1 and pcntl available the ranges run in parallel child
     * processes; each child writes its own temp file and then exits, so the OS
     * reclaims its memory before the parent streams the XML back in order.
     *
     * @return list<string> temp files, in page order
     */
    private function extractChunks(string $real, ConvertOptions $options): array
    {
        [$first, $last] = $this->pageBounds($options);
        $workers = $this->workerCount($options);
        // pdfinfo costs ~10 ms - only pay for it when we can actually split work
        $total = $workers > 1 ? $this->pageCount($real) : 0;
        $ranges = $this->ranges($first, $last, $total, $workers);

        $jobs = [];

        foreach ($ranges as [$from, $to]) {
            $file = tempnam(sys_get_temp_dir(), 'docling-chunk-');

            if ($file === false) {
                continue;
            }

            $jobs[] = [
                'argv' => $this->buildPdfToHtmlCommand($real, $from, $to, $options),
                'file' => $file,
                'timeout' => $options->timeout,
            ];
        }

        AsyncExec::runToFiles($jobs, $workers, $options->parallel);

        $ordered = [];

        foreach ($jobs as $job) {
            if (is_file($job['file']) && (int) filesize($job['file']) > 0) {
                $ordered[] = $job['file'];
            } else {
                @unlink($job['file']);
            }
        }

        if ($ordered === []) {
            throw new ConversionException('pdftohtml produced no output.');
        }

        return $ordered;
    }

    /**
     * @return list<string>
     */
    private function buildPdfToHtmlCommand(string $real, ?int $from, ?int $to, ConvertOptions $options): array
    {
        $command = [Process::which('pdftohtml'), '-q', '-xml', '-i'];

        $password = $options->extra['password'] ?? null;

        if (is_string($password) && $password !== '') {
            $command[] = '-upw';
            $command[] = $password;
        }

        $command[] = '-stdout';

        if ($from !== null && $from > 0) {
            $command[] = '-f';
            $command[] = (string) $from;
        }

        if ($to !== null && $to > 0) {
            $command[] = '-l';
            $command[] = (string) $to;
        }

        $command[] = $real;

        return $command;
    }

    /**
     * @return list<array{0:int,1:int}>
     */
    private function ranges(int $first, int $last, int $total, int $workers): array
    {
        if ($workers <= 1 || $total <= 1) {
            return [[$first, $last]];
        }

        $from = $first > 0 ? $first : 1;
        $to = $last > 0 ? min($last, $total) : $total;

        if ($to - $from + 1 <= 1) {
            return [[$first, $last]];
        }

        $size = (int) ceil(($to - $from + 1) / $workers);
        $size = max(1, $size);
        $ranges = [];

        for ($page = $from; $page <= $to; $page += $size) {
            $ranges[] = [$page, min($to, $page + $size - 1)];
        }

        return $ranges;
    }

    private function workerCount(ConvertOptions $options): int
    {
        if (!function_exists('pcntl_fork')) {
            return 1;
        }

        // Forking from a library must be opt-in: $options->workers <= 1 stays serial.
        return $options->workers > 1 ? min(16, $options->workers) : 1;
    }

    private function pageCount(string $real): int
    {
        if (!Process::available('pdfinfo')) {
            return 0;
        }

        try {
            $output = Process::run([Process::which('pdfinfo'), $real], null, 15);
        } catch (ConversionException) {
            return 0;
        }

        return preg_match('/^Pages:\s+(\d+)/m', $output, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * Raster images embedded in the PDF, written next to the document (or to
     * $options->extra['image_output_dir']).
     */
    private function extractImages(string $real, ConvertOptions $options, DoclingDocument $doc): void
    {
        if (!Process::available('pdfimages')) {
            return;
        }

        $directory = $options->extra['image_output_dir'] ?? null;

        if (!is_string($directory) || $directory === '') {
            $directory = sys_get_temp_dir() . '/docling-images-' . bin2hex(random_bytes(4));
        }

        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            return;
        }

        $prefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'image';

        try {
            Process::run([Process::which('pdfimages'), '-png', '-p', $real, $prefix], null, $options->timeout);
        } catch (ConversionException) {
            return;
        }

        $ocrImages = (bool) ($options->extra['ocr_images'] ?? false) && $options->ocr;

        foreach (glob($prefix . '-*.*') ?: [] as $file) {
            if (@filesize($file) < 8192) {
                @unlink($file);
                continue;
            }

            $page = null;

            // pdfimages -p names files prefix-<page>-<image>.<ext>
            if (preg_match('/-(\d+)-(\d+)\.[A-Za-z0-9]+$/', $file, $match) === 1) {
                $page = (int) $match[1];
            }

            $doc->addPicture($file, [], $page);

            if ($ocrImages && $page !== null && Ocr::available()) {
                try {
                    $text = trim(Ocr::read($file, $options->extra, $options->timeout));

                    if ($text !== '') {
                        $doc->addText($text, TextItem::LABEL_PARAGRAPH, 0, $page);
                    }
                } catch (\Throwable) {
                    // keep the picture even when OCR fails
                }
            }
        }
    }

    private function readWithPdfToText(string $real, DoclingDocument $doc, ConvertOptions $options): void
    {
        [$first, $last] = $this->pageBounds($options);
        $command = [Process::which('pdftotext'), '-layout', '-enc', 'UTF-8'];

        if ($first > 0) {
            $command[] = '-f';
            $command[] = (string) $first;
        }

        if ($last > 0) {
            $command[] = '-l';
            $command[] = (string) $last;
        }

        $command[] = $real;
        $command[] = '-';

        $text = Process::run($command, null, $options->timeout);

        if (trim($text) === '' && $options->ocr && $this->ocrAvailable()) {
            $this->readWithOcr($real, $doc, $options);

            return;
        }

        $pages = explode("\f", $text);
        $pageNumber = 0;

        foreach ($pages as $pageText) {
            if (trim($pageText) === '') {
                continue;
            }

            $pageNumber++;

            foreach ($this->paragraphs($pageText) as $paragraph) {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0, $pageNumber);
            }
        }
    }

    /**
     * Pure-PHP backend: no poppler, no shell, no binary of any kind.
     *
     * smalot/pdfparser decodes content streams and fonts; we take its
     * text matrices (x, y and - when available - font id/size) and feed them
     * through the same LayoutAnalyzer used for the poppler path, so column
     * detection, reading order and table heuristics still apply.
     */
    private function readWithSmalot(string $real, DoclingDocument $doc, ConvertOptions $options): void
    {
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($real);
        $analyzer = new LayoutAnalyzer($options);

        $pageNumber = 0;
        $produced = 0;

        foreach ($pdf->getPages() as $page) {
            $pageNumber++;
            $width = $this->pageWidth($page);
            $lines = [];

            try {
                $runs = $page->getDataTm();
            } catch (\Throwable) {
                $runs = [];
            }

            foreach ($runs as $run) {
                $matrix = $run[0] ?? null;

                if (!is_array($matrix)) {
                    continue;
                }

                $text = trim((string) ($run[1] ?? ''));

                if ($text === '') {
                    continue;
                }

                $size = isset($run[3]) && (float) $run[3] > 0 ? (float) $run[3] : 0.0;
                $height = $size > 0 ? $size : 10.0;
                $left = (float) ($matrix[4] ?? 0);
                $top = $this->flipY((float) ($matrix[5] ?? 0), $page);

                $lines[] = new Line(
                    $text,
                    $left,
                    $top,
                    $this->estimateWidth($text, $height),
                    $height,
                    $height
                );
            }

            if ($lines === []) {
                foreach ($this->paragraphs($page->getText()) as $paragraph) {
                    $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0, $pageNumber);
                    $produced++;
                }

                continue;
            }

            foreach ($analyzer->analyze($lines, $width) as $block) {
                if (($block['type'] ?? '') === 'table') {
                    $doc->addTable($block['grid'], $block['captions'] ?? [], $pageNumber);
                } else {
                    $doc->addText(
                        (string) ($block['text'] ?? ''),
                        (string) ($block['label'] ?? TextItem::LABEL_PARAGRAPH),
                        (int) ($block['level'] ?? 0),
                        $pageNumber
                    );
                }

                $produced++;
            }
        }

        if ($produced === 0) {
            throw new ConversionException(
                'PDF produced no extractable text. If it is a scan, enable OCR (install tesseract) '
                . 'or point Converter at a docling-serve instance.'
            );
        }
    }

    /**
     * PDF user space has y growing upwards; the layout analyzer expects
     * top-down coordinates, so flip around the page height.
     *
     * @param object $page
     */
    private function flipY(float $y, $page): float
    {
        $height = 0.0;

        try {
            $box = $page->get('MediaBox');

            if (is_array($box) && count($box) >= 4) {
                $height = (float) $box[3] - (float) $box[1];
            }
        } catch (\Throwable) {
            $height = 0.0;
        }

        return $height > 1 ? $height - $y : 792.0 - $y;
    }

    /**
     * @param object $page
     */
    private function pageWidth($page): float
    {
        try {
            $box = $page->get('MediaBox');

            if (is_array($box) && count($box) >= 4) {
                $width = (float) $box[2] - (float) $box[0];

                if ($width > 1) {
                    return $width;
                }
            }
        } catch (\Throwable) {
            // fall through
        }

        return 612.0;
    }

    /**
     * Rough advance-width estimate (~0.5 em per character) for proportional
     * fonts. Only used for column/table geometry, never for the exported text.
     */
    private function estimateWidth(string $text, float $size): float
    {
        return max(1.0, mb_strlen($text) * $size * 0.5);
    }

    private function readWithOcr(string $real, DoclingDocument $doc, ConvertOptions $options): void
    {
        $limit = $options->maxPages > 0 ? $options->maxPages : 10;
        $language = null;

        for ($page = 1; $page <= $limit; $page++) {
            $image = $this->rasterize($real, $page, $options);

            if ($image === null) {
                break;
            }

            try {
                // Detect once from the first page, then reuse for the document -
                // same strategy as runOcr() so scanned PDFs stay fast.
                $language ??= Ocr::languageForImage($image, $options->extra, $options->timeout);
                $text = trim(Process::run(
                    Ocr::command($image, $language, $options->extra),
                    null,
                    $options->timeout
                ));
            } catch (ConversionException) {
                $text = '';
            } finally {
                @unlink($image);
            }

            if ($text === '') {
                break;
            }

            foreach ($this->paragraphs($text) as $paragraph) {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0, $page);
            }
        }
    }

    private function rasterize(string $real, int $pageNumber, ConvertOptions $options): ?string
    {
        $prefix = (string) tempnam(sys_get_temp_dir(), 'docling-ocr-');
        @unlink($prefix);

        try {
            Process::run([
                Process::which('pdftoppm'),
                '-f', (string) $pageNumber,
                '-l', (string) $pageNumber,
                '-r', '200',
                '-gray',
                '-png',
                '-singlefile',
                $real,
                $prefix,
            ], null, $options->timeout);
        } catch (ConversionException) {
            return null;
        }

        $image = $prefix . '.png';

        return is_file($image) ? $image : null;
    }

    private function ocrAvailable(): bool
    {
        return Process::available('pdftoppm') && Process::available('tesseract');
    }

    /**
     * @return array{0:int,1:int} [first, last] page bounds, 0 = unbounded
     */
    private function pageBounds(ConvertOptions $options): array
    {
        $first = 0;
        $last = $options->maxPages > 0 ? $options->maxPages : 0;

        if ($options->pageRange !== []) {
            $range = $options->pageRange[0];

            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $range, $m) === 1) {
                $first = (int) $m[1];
                $last = (int) $m[2];
            } elseif (preg_match('/^(\d+)$/', $range, $m) === 1) {
                $first = (int) $m[1];
                $last = (int) $m[1];
            }
        }

        return [$first, $last];
    }

    /**
     * @return list<string>
     */
    private function paragraphs(string $text): array
    {
        $blocks = preg_split('/\n\s*\n/u', str_replace("\r\n", "\n", $text)) ?: [];
        $out = [];

        foreach ($blocks as $block) {
            $paragraph = trim((string) preg_replace('/[ \t]+/u', ' ', $block));

            if ($paragraph !== '') {
                $out[] = $paragraph;
            }
        }

        return $out;
    }
}
