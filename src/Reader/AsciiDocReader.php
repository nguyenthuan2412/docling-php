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
 * AsciiDoc reader (single pass, streaming).
 *
 * Handles: document title (=), sections (==, ===, ...), delimited listing /
 * literal blocks (----, ....), tables (|===), unordered/ordered lists,
 * admonitions (NOTE:/TIP:/WARNING:), comments (//) and attribute entries
 * (:name: value).
 */
final class AsciiDocReader implements ReaderInterface
{
    public function name(): string
    {
        return 'asciidoc';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['adoc', 'asciidoc', 'asc'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $mode = 'text';
        $code = [];
        $rows = [];
        $paragraph = [];

        $flushParagraph = function () use (&$paragraph, $doc): void {
            if ($paragraph === []) {
                return;
            }

            $text = trim(implode(' ', $paragraph));
            $paragraph = [];

            if ($text !== '') {
                $doc->addText($text, TextItem::LABEL_PARAGRAPH);
            }
        };

        $flushCode = function () use (&$code, $doc): void {
            if ($code !== []) {
                $doc->addText(implode("\n", $code), TextItem::LABEL_CODE);
                $code = [];
            }
        };

        $flushTable = function () use (&$rows, $doc): void {
            if ($rows === []) {
                return;
            }

            $width = 0;

            foreach ($rows as $row) {
                $width = max($width, count($row));
            }

            foreach ($rows as $index => $row) {
                $rows[$index] = array_pad($row, $width, ['t' => '']);
            }

            $doc->addTable($rows);
            $rows = [];
        };

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\r\n");
            $trimmed = trim($line);

            // block delimiters
            if ($mode === 'code') {
                if ($trimmed === '----' || $trimmed === '....') {
                    $flushCode();
                    $mode = 'text';
                } else {
                    $code[] = $line;
                }

                continue;
            }

            if ($mode === 'table') {
                if (str_starts_with($trimmed, '|===')) {
                    $flushTable();
                    $mode = 'text';
                    continue;
                }

                if (str_starts_with($trimmed, '|')) {
                    $cells = array_map(
                        static fn (string $cell): array => ['t' => trim($cell)],
                        array_values(array_filter(
                            explode('|', ltrim($trimmed, '|')),
                            static fn (string $cell): bool => trim($cell) !== ''
                        ))
                    );

                    if ($cells !== []) {
                        $rows[] = $cells;
                    }
                }

                continue;
            }

            if ($trimmed === '----' || $trimmed === '....') {
                $flushParagraph();
                $mode = 'code';
                continue;
            }

            if (str_starts_with($trimmed, '|===')) {
                $flushParagraph();
                $mode = 'table';
                continue;
            }

            if ($trimmed === '' || $trimmed === '////' || str_starts_with($trimmed, '//')) {
                $flushParagraph();
                continue;
            }

            if (preg_match('/^:[\w-]+:.*$/', $trimmed) === 1 || preg_match('/^\[.*\]$/', $trimmed) === 1) {
                $flushParagraph();
                continue;
            }

            if (preg_match('/^(={1,6})\s+(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $level = strlen($m[1]);

                if ($level === 1) {
                    $doc->addText(trim($m[2]), TextItem::LABEL_TITLE, 1);
                } else {
                    $doc->addText(trim($m[2]), TextItem::LABEL_SECTION, min(6, $level - 1));
                }

                continue;
            }

            if (preg_match('/^(NOTE|TIP|IMPORTANT|WARNING|CAUTION):\s*(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addText($m[1] . ': ' . trim($m[2]), TextItem::LABEL_PARAGRAPH);
                continue;
            }

            if (preg_match('/^([\*\-\.]+|\d+\.)\s+(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addText(trim($m[2]), TextItem::LABEL_LIST);
                continue;
            }

            if (preg_match('/^!\[(.*?)\]\((.*?)\)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addPicture($m[2], $m[1] === '' ? [] : [trim($m[1])]);
                continue;
            }

            $paragraph[] = $this->inline($trimmed);
        }

        $flushCode();
        $flushTable();
        $flushParagraph();
        fclose($handle);

        if ($doc->isEmpty()) {
            throw new ConversionException('AsciiDoc produced no content.');
        }
    }

    private function inline(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/su', '$1', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*/su', '$1', $text) ?? $text;
        $text = preg_replace('/_(.+?)_/su', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]*)`/u', '$1', $text) ?? $text;

        return trim($text);
    }
}
