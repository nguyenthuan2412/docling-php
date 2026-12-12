<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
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
        if (!Process::available('tesseract')) {
            throw new ConversionException(
                'tesseract is required for image OCR. Install it ("brew install tesseract" / "apt install tesseract-ocr").'
            );
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        $command = [Process::which('tesseract'), $real, 'stdout'];

        if (isset($options->extra['ocr_lang'])) {
            $command[] = '-l';
            $command[] = (string) $options->extra['ocr_lang'];
        }

        $text = Process::run($command, null, $options->timeout);
        $paragraphs = preg_split('/\n\s*\n/u', trim($text)) ?: [];

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim((string) preg_replace('/[ \t]+/u', ' ', $paragraph));

            if ($paragraph !== '') {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0, 1);
            }
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('OCR produced no text.');
        }
    }
}
