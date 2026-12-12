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
 * Single-pass Markdown reader (no lookahead, no full-file buffer).
 *
 * Pipes are buffered until the block ends, then interpreted as a table if a
 * GFM delimiter row is present, otherwise as paragraphs.
 */
final class MarkdownReader implements ReaderInterface
{
    public function name(): string
    {
        return 'markdown';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['md', 'markdown', 'mdown', 'mkd'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        /** @var list<string> $pipeBuffer */
        $pipeBuffer = [];
        /** @var list<string> $paragraph */
        $paragraph = [];
        $inCode = false;
        $code = [];
        $codeFence = '';

        $flushParagraph = function () use (&$paragraph, $doc): void {
            if ($paragraph === []) {
                return;
            }

            $text = $this->inline(implode(' ', $paragraph));
            $paragraph = [];

            if ($text !== '') {
                $doc->addText($text, TextItem::LABEL_PARAGRAPH);
            }
        };

        $flushPipes = function () use (&$pipeBuffer, $doc, $flushParagraph): void {
            if ($pipeBuffer === []) {
                return;
            }

            $block = $pipeBuffer;
            $pipeBuffer = [];

            $rows = [];
            $isTable = count($block) >= 2 && $this->isDelimiterRow($block[1]);

            foreach ($block as $index => $line) {
                if ($isTable && ($index === 1 || $this->isDelimiterRow($line))) {
                    continue;
                }

                $cells = array_map(
                    static fn (string $cell): array => ['t' => trim($cell)],
                    $this->splitRow($line)
                );

                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }

            if ($isTable && $rows !== []) {
                $width = 0;

                foreach ($rows as $row) {
                    $width = max($width, count($row));
                }

                foreach ($rows as $index => $row) {
                    $rows[$index] = array_pad($row, $width, ['t' => '']);
                }

                $doc->addTable($rows);
            } else {
                foreach ($rows as $row) {
                    $line = $this->inline(implode(' ', array_map(static fn (array $c): string => $c['t'], $row)));

                    if ($line !== '') {
                        $doc->addText($line, TextItem::LABEL_PARAGRAPH);
                    }
                }
            }

            unset($flushParagraph);
        };

        $setextTitle = null;

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\r\n");
            $trimmed = trim($line);

            if ($inCode) {
                if (str_starts_with($trimmed, $codeFence)) {
                    $doc->addText(implode("\n", $code), TextItem::LABEL_CODE);
                    $code = [];
                    $inCode = false;
                } else {
                    $code[] = $line;
                }

                continue;
            }

            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $m) === 1) {
                $flushPipes();
                $flushParagraph();
                $inCode = true;
                $codeFence = $m[1];
                continue;
            }

            if ($trimmed === '') {
                $flushPipes();
                $flushParagraph();
                continue;
            }

            if (str_starts_with($trimmed, '|')) {
                $flushParagraph();
                $pipeBuffer[] = $trimmed;
                continue;
            }

            $flushPipes();

            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addText($this->inline(trim($m[2], '# ')), TextItem::LABEL_TITLE, strlen($m[1]));
                continue;
            }

            // setext: a single-line paragraph followed by === or ---
            if (preg_match('/^(=+|-{3,})$/', $trimmed) === 1) {
                if (count($paragraph) === 1) {
                    $level = str_starts_with($trimmed, '=') ? 1 : 2;
                    $doc->addText($this->inline($paragraph[0]), TextItem::LABEL_TITLE, $level);
                    $paragraph = [];
                }

                continue;
            }

            if (preg_match('/^>\s?(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addText($this->inline($m[1]), TextItem::LABEL_PARAGRAPH);
                continue;
            }

            if (preg_match('/^([-*+]|\d+[.)])\s+(.*)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addText($this->inline($m[2]), TextItem::LABEL_LIST);
                continue;
            }

            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trimmed) === 1) {
                $flushParagraph();
                continue;
            }

            if (preg_match('/^!\[(.*?)\]\((.*?)\)$/', $trimmed, $m) === 1) {
                $flushParagraph();
                $doc->addPicture($m[2], $m[1] === '' ? [] : [$m[1]]);
                continue;
            }

            if (preg_match('/^<[^>]+>/', $trimmed) === 1) {
                $flushParagraph();
                $text = $this->inline(strip_tags($trimmed));

                if ($text !== '') {
                    $doc->addText($text, TextItem::LABEL_PARAGRAPH);
                }

                continue;
            }

            $paragraph[] = $trimmed;
        }

        if ($inCode && $code !== []) {
            $doc->addText(implode("\n", $code), TextItem::LABEL_CODE);
        }

        $flushPipes();
        $flushParagraph();
        fclose($handle);
    }

    /**
     * @return list<string>
     */
    private function splitRow(string $line): array
    {
        $line = trim($line);

        if (str_starts_with($line, '|')) {
            $line = substr($line, 1);
        }

        if (str_ends_with($line, '|')) {
            $line = substr($line, 0, -1);
        }

        return explode('|', $line);
    }

    private function isDelimiterRow(string $line): bool
    {
        return preg_match('/^\|?[\s:|-]+\|?$/', trim($line)) === 1
            && str_contains($line, '-')
            && count(array_filter(explode('|', trim($line, " |\t")))) > 0;
    }

    /**
     * Strip inline markdown emphasis / links but keep the words.
     */
    private function inline(string $text): string
    {
        $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/su', '$1', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*/su', '$1', $text) ?? $text;
        $text = preg_replace('/__(.+?)__/su', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]*)`/u', '$1', $text) ?? $text;

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
