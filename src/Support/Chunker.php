<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;

/**
 * Header-aware chunker for RAG, in pure PHP.
 *
 * Splits a DoclingDocument along document structure (titles / section headers)
 * and a character budget, instead of blindly slicing a big string:
 *
 *  - a new title/section_header starts a new section; chunks carry the heading
 *    path they belong to ("1. Intro > 1.2 Method") as a text prefix,
 *  - each chunk records the source refs and page(s) it came from, so a hit can
 *    be traced back to the document,
 *  - oversized blocks are split on word boundaries, not mid-word.
 *
 * It is not a tokeniser - `maxChars` is a character budget (~4 chars/token for
 * English text). Good enough to bound context size; no dependencies.
 */
final class Chunker
{
    private int $maxChars;

    private int $overlap;

    private int $minChars;

    /** @var callable|null custom length (e.g. token counter) */
    private $measure;

    /** @var list<array{text:string,page:?int,pages:list<int>,headings:list<string>,refs:list<string>}> */
    private array $chunks = [];

    private string $buffer = '';

    /** @var list<int> */
    private array $pages = [];

    /** @var list<string> */
    private array $refs = [];

    /** @var array<int,string> */
    private array $headings = [];

    public function __construct(int $maxChars = 2000, int $overlap = 0, int $minChars = 0, ?callable $measure = null)
    {
        $this->maxChars = max(1, $maxChars);
        $this->overlap = max(0, min($overlap, intdiv($this->maxChars, 2)));
        $this->minChars = max(0, min($minChars, $this->maxChars));
        $this->measure = $measure;
    }

    /**
     * @return list<array{text:string,page:?int,pages:list<int>,headings:list<string>,refs:list<string>}>
     */
    public function chunk(DoclingDocument $doc): array
    {
        $this->reset();

        foreach ($doc->body() as [$collection, $index]) {
            if ($collection === 'texts') {
                $this->chunkText($doc->texts()[$index]);
                continue;
            }

            if ($collection === 'tables') {
                $table = $doc->tables()[$index];
                $rows = [];

                foreach ($table->grid as $row) {
                    $rows[] = implode(' | ', array_map(
                        static fn (array $cell): string => trim($cell['t'] ?? ''),
                        $row
                    ));
                }

                $this->ingest(implode("\n", $rows), $table->page, $table->selfRef);
                continue;
            }

            $picture = $doc->pictures()[$index];
            $caption = trim(implode(' ', $picture->captions));

            if ($caption !== '') {
                $this->ingest('[' . $caption . ']', $picture->page, $picture->selfRef);
            }
        }

        foreach ($doc->keyValues() as $item) {
            $this->ingest(
                (string) ($item['key'] ?? '') . ': ' . (string) ($item['value'] ?? ''),
                isset($item['prov'][0]['page_no']) ? (int) $item['prov'][0]['page_no'] : null,
                (string) ($item['self_ref'] ?? '')
            );
        }

        foreach ($doc->formItems() as $item) {
            $this->ingest(
                (string) ($item['name'] ?? '') . ': ' . (string) ($item['value'] ?? ''),
                isset($item['prov'][0]['page_no']) ? (int) $item['prov'][0]['page_no'] : null,
                (string) ($item['self_ref'] ?? '')
            );
        }

        $this->flush();
        $this->mergeSmall();

        return $this->chunks;
    }

    private function chunkText(TextItem $item): void
    {
        $text = trim($item->text);

        if ($text === '') {
            return;
        }

        if ($item->label === TextItem::LABEL_TITLE || $item->label === TextItem::LABEL_SECTION) {
            $this->flush();
            $this->pushHeading($item);

            return;
        }

        $piece = match ($item->label) {
            TextItem::LABEL_LIST => '- ' . $text,
            default => $text,
        };

        $this->ingest($piece, $item->page, $item->selfRef);
    }

    private function pushHeading(TextItem $item): void
    {
        $level = max(1, min(6, $item->level > 0 ? $item->level : 1));
        $text = trim($item->text);
        $this->headings[$level] = $text;

        foreach (array_keys($this->headings) as $depth) {
            if ($depth > $level) {
                unset($this->headings[$depth]);
            }
        }

        ksort($this->headings);
    }

    private function ingest(string $piece, ?int $page, string $ref): void
    {
        $piece = trim($piece);

        if ($piece === '') {
            return;
        }

        if ($page !== null && !in_array($page, $this->pages, true)) {
            $this->pages[] = $page;
        }

        if ($ref !== '' && !in_array($ref, $this->refs, true)) {
            $this->refs[] = $ref;
        }

        foreach ($this->split($piece) as $segment) {
            $this->append($segment);
        }
    }

    private function append(string $segment): void
    {
        if ($this->buffer !== '' && $this->length($this->buffer . "\n" . $segment) > $this->maxChars) {
            $tail = $this->overlap > 0 ? mb_substr($this->buffer, -$this->overlap) : '';
            $this->flush();
            $this->buffer = $tail;
        }

        $this->buffer = $this->buffer === '' ? $segment : $this->buffer . "\n" . $segment;
    }

    /**
     * @return list<string>
     */
    private function split(string $piece): array
    {
        if ($this->length($piece) <= $this->maxChars) {
            return [$piece];
        }

        $segments = [];
        $remaining = $piece;

        while ($this->length($remaining) > $this->maxChars) {
            $cut = $this->cut($remaining);

            if ($cut < 1) {
                $cut = 1;
            }

            $segments[] = mb_substr($remaining, 0, $cut);
            $remaining = ltrim(mb_substr($remaining, $cut));
        }

        if ($remaining !== '') {
            $segments[] = $remaining;
        }

        return $segments;
    }

    private function length(string $text): int
    {
        if ($this->measure !== null) {
            return max(0, (int) ($this->measure)($text));
        }

        return mb_strlen($text);
    }

    /**
     * Largest prefix that fits the budget (character or token based),
     * snapped back to a sentence/word boundary when possible.
     */
    private function cut(string $text): int
    {
        if ($this->measure === null) {
            $window = mb_substr($text, 0, $this->maxChars);

            return $this->boundaryCut($window, $this->maxChars);
        }

        $low = 1;
        $high = mb_strlen($text);
        $best = 1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->length(mb_substr($text, 0, $middle)) <= $this->maxChars) {
                $best = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $this->boundaryCut(mb_substr($text, 0, $best), $best);
    }

    private function boundaryCut(string $window, int $maxChars): int
    {
        $sentenceCut = null;

        foreach (['. ', '! ', '? ', '; ', ': ', "\n"] as $needle) {
            $position = mb_strrpos($window, $needle);

            if ($position !== false && $position >= intdiv($maxChars, 2)
                && ($sentenceCut === null || $position + 1 > $sentenceCut)
            ) {
                $sentenceCut = $position + 1;
            }
        }

        if ($sentenceCut !== null) {
            return $sentenceCut;
        }

        $lastSpace = mb_strrpos($window, ' ');

        if ($lastSpace !== false && $lastSpace >= intdiv($maxChars, 2)) {
            return $lastSpace;
        }

        return $maxChars;
    }

    private function flush(): void
    {
        $body = trim($this->buffer);
        $this->buffer = '';

        if ($body === '') {
            $this->pages = [];
            $this->refs = [];

            return;
        }

        $headings = array_values($this->headings);
        $prefix = $headings === [] ? '' : implode(' > ', $headings) . "\n\n";

        $this->chunks[] = [
            'text' => trim($prefix . $body),
            'page' => $this->pages[0] ?? null,
            'pages' => $this->pages,
            'headings' => $headings,
            'refs' => $this->refs,
        ];

        $this->pages = [];
        $this->refs = [];
    }

    /**
     * Merge trailing fragments shorter than minChars into the previous chunk
     * when they share the same heading context.
     */
    private function mergeSmall(): void
    {
        if ($this->minChars <= 0 || count($this->chunks) < 2) {
            return;
        }

        $merged = [];

        foreach ($this->chunks as $chunk) {
            $last = count($merged) - 1;

            if ($last >= 0
                && $this->length($chunk['text']) < $this->minChars
                && $merged[$last]['headings'] === $chunk['headings']
            ) {
                $merged[$last]['text'] .= "\n\n" . $chunk['text'];
                $merged[$last]['pages'] = array_values(array_unique(array_merge($merged[$last]['pages'], $chunk['pages'])));
                $merged[$last]['refs'] = array_values(array_unique(array_merge($merged[$last]['refs'], $chunk['refs'])));
                $merged[$last]['page'] = $merged[$last]['pages'][0] ?? $merged[$last]['page'];

                continue;
            }

            $merged[] = $chunk;
        }

        $this->chunks = $merged;
    }

    private function reset(): void
    {
        $this->chunks = [];
        $this->buffer = '';
        $this->pages = [];
        $this->refs = [];
        $this->headings = [];
    }
}
