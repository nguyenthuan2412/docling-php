<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Ocr;
use DoclingPhp\Support\Process;

/**
 * Image reader (PNG/JPG/TIFF/BMP/WEBP) via the system tesseract binary.
 *
 * tesseract is C++ and single-binary - for plain text it is markedly faster
 * than the ONNX OCR pipelines docling ships, at some accuracy cost on hard
 * layouts. Enable with ConvertOptions::withOcr(true).
 */
final class ImageReader implements ReaderInterface
{
    public function name(): string
    {
        return 'image';
    }

    public function supports(string $path): bool
    {
        return Mime::isImage($path);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!Ocr::available()) {
            throw new ConversionException(
                'tesseract is required for image OCR - run "php vendor/bin/docling setup --yes".'
            );
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        // Language is detected from the page itself (script candidates ->
        // one combined pass -> diacritic/stopword scoring), so Vietnamese,
        // Cyrillic, Arabic, CJK … are not silently OCR-ed as English.
        $confidence = null;

        if (($options->extra['ocr_confidence'] ?? false)) {
            $result = Ocr::readWithConfidence($real, $options->extra, $options->timeout);

            if (($result['lines'] ?? []) !== []) {
                foreach ($result['lines'] as $line) {
                    $lineText = trim((string) ($line['text'] ?? ''));

                    if ($lineText !== '') {
                        $doc->addText($lineText, TextItem::LABEL_PARAGRAPH, 0, 1, [], $line['confidence'] ?? null);
                    }
                }

                if ($doc->isEmpty()) {
                    throw new ConversionException('OCR produced no text.');
                }

                return;
            }

            $text = $result['text'];
            $confidence = $result['confidence'] ?? null;
        } else {
            $text = Ocr::read($real, $options->extra, $options->timeout);
        }

        $paragraphs = preg_split('/\n\s*\n/u', trim($text)) ?: [];

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim((string) preg_replace('/[ \t]+/u', ' ', $paragraph));

            if ($paragraph !== '') {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0, 1, [], $confidence);
            }
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('OCR produced no text.');
        }
    }
}
