<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;

/**
 * Plain-text reader with a light heading heuristic (short standalone lines,
 * ALL-CAPS lines, numbered sections). No models involved.
 */
final class TxtReader implements ReaderInterface
{
    public function name(): string
    {
        return 'txt';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'txt';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $buffer = [];
        $first = true;

        $flush = function () use (&$buffer, $doc, &$first): void {
            if ($buffer === []) {
                return;
            }

            $text = trim(implode(' ', $buffer));
            $buffer = [];

            if ($text === '') {
                return;
            }

            $label = $this->classify($text, $first);
            $first = false;

            if ($label === TextItem::LABEL_SECTION) {
                $doc->addText($text, $label, 1);
            } else {
                $doc->addText($text, $label);
            }
        };

        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $flush();
                continue;
            }

            $buffer[] = $trimmed;
        }

        $flush();
        fclose($handle);

        if ($doc->isEmpty()) {
            throw new ConversionException('Text file is empty.');
        }
    }

    private function classify(string $text, bool $first): string
    {
        if ($first && mb_strlen($text) < 120) {
            return TextItem::LABEL_TITLE;
        }

        if (mb_strlen($text) > 90) {
            return TextItem::LABEL_PARAGRAPH;
        }

        if (preg_match('/^[A-Z0-9\s\-\.\:\/\(\)]{4,}$/u', $text) === 1) {
            return TextItem::LABEL_SECTION;
        }

        if (preg_match('/^\d+(\.\d+)*\.?\s+\S/', $text) === 1) {
            return TextItem::LABEL_SECTION;
        }

        return TextItem::LABEL_PARAGRAPH;
    }
}
