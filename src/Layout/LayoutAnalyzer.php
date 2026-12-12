<?php

declare(strict_types=1);

namespace DoclingPhp\Layout;

use DoclingPhp\ConvertOptions;
use DoclingPhp\Document\TextItem;

/**
 * Geometric layout analysis: replaces the ML layout model for digital PDFs.
 *
 * Pipeline per page:
 *   1. body font size  (character-weighted mode) - baseline for headings
 *   2. column bands    (x-projection profile over narrow lines)
 *   3. reading order   (spanning lines split the page into vertical segments,
 *                       then bands are read left -> right, top -> bottom)
 *   4. block grouping  (vertical gap + font size + horizontal overlap)
 *   5. classification  (table / heading / list / paragraph / code)
 *
 * Everything here is O(n log n) on the number of lines - typically a few
 * thousand per page - so it costs sub-milliseconds, versus hundreds of ms for
 * a DETR forward pass over the rendered page image.
 */
final class LayoutAnalyzer
{
    /** Lines narrower than this fraction of the page take part in column detection. */
    private const NARROW = 0.55;

    /** Lines wider than this are treated as full-width / spanning elements. */
    private const SPANNING = 0.65;

    /** Keep each visual PDF line as a newline (default on). */
    private readonly bool $preserveLineBreaks;

    public function __construct(private readonly ConvertOptions $options)
    {
        // Docling emits one line per paragraph in markdown, so default off.
        // Set extra['preserve_line_breaks'] = true to keep every visual line.
        $this->preserveLineBreaks = (bool) ($options->extra['preserve_line_breaks'] ?? false);
    }

    /**
     * @param list<Line> $lines
     *
     * @return list<array<string,mixed>> blocks: ['type'=>'text'|'table', ...]
     */
    public function analyze(array $lines, float $pageWidth): array
    {
        if ($lines === []) {
            return [];
        }

        $pageWidth = $pageWidth > 1 ? $pageWidth : 612.0;
        $bands = $this->bands($lines, $pageWidth);

        if (count($bands) <= 1) {
            $rows = $this->assembleRows($lines);

            return $this->mergeContinuations(
                $this->classifyAll($this->groupBlocks($rows), $this->bodySize($rows), $pageWidth)
            );
        }

        /** @var array<int,list<Line>> $perBand */
        $perBand = array_fill(0, count($bands), []);
        $spanning = [];

        foreach ($lines as $line) {
            if ($line->width > self::SPANNING * $pageWidth) {
                $spanning[] = $line;
                continue;
            }

            $perBand[$this->bandOf($line, $bands)][] = $line;
        }

        // Table pages show up as several narrow bands (each cell is a separate
        // poppler text run); two-column text shows up as bands whose lines fill
        // the band width. Only in the table case may runs sharing a baseline be
        // joined back into one row.
        if ($this->looksLikeTable($perBand, $bands)) {
            $rows = $this->assembleRows($lines);

            return $this->mergeContinuations(
                $this->classifyAll($this->groupBlocks($rows), $this->bodySize($rows), $pageWidth)
            );
        }

        $rows = $spanning;

        foreach ($perBand as $bandLines) {
            foreach ($this->assembleRows($bandLines) as $row) {
                $rows[] = $row;
            }
        }

        return $this->mergeContinuations(
            $this->multiColumn($rows, $bands, $this->bodySize($rows), $pageWidth)
        );
    }

    /**
     * @param array<int,list<Line>>               $perBand
     * @param list<array{left:float,right:float}> $bands
     */
    private function looksLikeTable(array $perBand, array $bands): bool
    {
        $active = 0;
        $narrow = 0;

        foreach ($perBand as $index => $bandLines) {
            if ($bandLines === []) {
                continue;
            }

            $active++;
            $bandWidth = max(1.0, $bands[$index]['right'] - $bands[$index]['left']);
            $total = 0.0;

            foreach ($bandLines as $line) {
                $total += $line->width;
            }

            if (($total / count($bandLines)) < 0.55 * $bandWidth) {
                $narrow++;
            }
        }

        // Two bands of short lines are a two-column article, not a table.
        // A real table has at least three columns whose cells are all narrow.
        return $active >= 3 && $narrow === $active;
    }

    /**
     * Joins text runs that share a baseline into a single logical row.
     *
     * poppler emits one <text> element per positioned run, so a table row like
     * "Widget-1 | 10 | 2.50 | In stock" arrives as four separate lines. Large
     * horizontal gaps become triple spaces, which the table heuristic then uses
     * as cell separators.
     *
     * @param list<Line> $lines
     *
     * @return list<Line>
     */
    private function assembleRows(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        usort($lines, static function (Line $a, Line $b): int {
            return ($a->centerY() <=> $b->centerY()) ?: ($a->left <=> $b->left);
        });

        $rows = [];
        /** @var list<Line> $current */
        $current = [];
        $anchor = null;

        foreach ($lines as $line) {
            if ($anchor === null) {
                $current = [$line];
                $anchor = $line;
                continue;
            }

            $overlap = min($line->bottom(), $anchor->bottom()) - max($line->top, $anchor->top);
            $reference = max(1.0, min($line->height, $anchor->height));

            if ($overlap >= 0.5 * $reference) {
                $current[] = $line;
                continue;
            }

            $rows[] = $this->mergeRow($current);
            $current = [$line];
            $anchor = $line;
        }

        if ($current !== []) {
            $rows[] = $this->mergeRow($current);
        }

        return $rows;
    }

    /**
     * @param list<Line> $row
     */
    private function mergeRow(array $row): Line
    {
        usort($row, static fn (Line $a, Line $b): int => $a->left <=> $b->left);

        $text = '';
        $previousRight = null;
        $left = null;
        $right = null;
        $height = 0.0;
        $size = 0.0;
        $lastLine = null;
        $allBold = true;

        foreach ($row as $line) {
            if ($previousRight !== null) {
                $gap = $line->left - $previousRight;
                $spaceWidth = max(1.0, $line->size * 0.3);
                $hasSpace = ($lastLine !== null && $lastLine->spaceAfter) || $line->spaceBefore;

                if ($gap >= 1.8 * $spaceWidth) {
                    $text .= '   ';
                } elseif ($hasSpace || $gap > 0.15 * $line->size) {
                    $text .= ' ';
                }
                // else: runs split only by a font change inside a word
                // (e.g. italic emphasis) - concatenate without a space.
            }

            $text .= $line->text;
            $allBold = $allBold && $line->bold;
            $previousRight = max($previousRight ?? $line->right(), $line->right());
            $left = $left === null ? $line->left : min($left, $line->left);
            $right = $right === null ? $line->right() : max($right, $line->right());
            $height = max($height, $line->height);
            $size = max($size, $line->size);
            $lastLine = $line;
        }

        $first = $row[0];
        $left ??= $first->left;
        $right ??= $first->right();

        return new Line(
            $text,
            $left,
            $first->top,
            $right - $left,
            $height ?: $first->height,
            $size ?: $first->size,
            $first->font,
            $first->spaceBefore,
            $lastLine !== null ? $lastLine->spaceAfter : $first->spaceAfter,
            $allBold
        );
    }

    /**
     * @param list<Line> $lines
     */
    private function bodySize(array $lines): float
    {
        $histogram = [];

        foreach ($lines as $line) {
            $key = (string) round($line->size, 1);
            $histogram[$key] = ($histogram[$key] ?? 0) + $line->length();
        }

        arsort($histogram);
        $key = array_key_first($histogram);

        return $key !== null ? max(1.0, (float) $key) : 10.0;
    }

    /**
     * Column bands via an x-projection profile: buckets covered by a body line
     * are "busy", wide empty runs are column gutters.
     *
     * @param list<Line> $lines
     *
     * @return list<array{left:float,right:float}>
     */
    private function bands(array $lines, float $pageWidth): array
    {
        $bucketSize = 2.0;
        $bucketCount = (int) ceil($pageWidth / $bucketSize) + 1;
        $busy = array_fill(0, $bucketCount, false);
        $marked = 0;

        foreach ($lines as $line) {
            if ($line->width > self::NARROW * $pageWidth || $line->width <= 0) {
                continue;
            }

            $from = max(0, (int) floor($line->left / $bucketSize));
            $to = min($bucketCount - 1, (int) ceil($line->right() / $bucketSize));

            for ($index = $from; $index <= $to; $index++) {
                $busy[$index] = true;
            }

            $marked++;
        }

        if ($marked < 6) {
            return [['left' => 0.0, 'right' => $pageWidth]];
        }

        $minGapBuckets = (int) max(4, round(($pageWidth * 0.018) / $bucketSize));
        $edges = [0.0];
        $runStart = null;

        for ($index = 0; $index < $bucketCount; $index++) {
            if (!$busy[$index]) {
                $runStart ??= $index;
                continue;
            }

            if ($runStart !== null) {
                $length = $index - $runStart;

                if ($length >= $minGapBuckets && $runStart > 2 && $index < $bucketCount - 2) {
                    $edges[] = $runStart * $bucketSize;
                }

                $runStart = null;
            }
        }

        if (count($edges) === 1) {
            return [['left' => 0.0, 'right' => $pageWidth]];
        }

        $edges[] = $pageWidth;
        $bands = [];

        for ($index = 0; $index < count($edges) - 1; $index++) {
            $bands[] = ['left' => $edges[$index], 'right' => $edges[$index + 1]];
        }

        return $bands;
    }

    /**
     * @param list<Line>                  $lines
     * @param list<array{left:float,right:float}> $bands
     *
     * @return list<array<string,mixed>>
     */
    private function multiColumn(array $lines, array $bands, float $bodySize, float $pageWidth): array
    {
        $spanning = [];
        /** @var array<int,list<Line>> $perBand */
        $perBand = array_fill(0, count($bands), []);

        foreach ($lines as $line) {
            if ($line->width > self::SPANNING * $pageWidth) {
                $spanning[] = $line;
                continue;
            }

            $perBand[$this->bandOf($line, $bands)][] = $line;
        }

        usort($spanning, static fn (Line $a, Line $b): int => $a->top <=> $b->top);

        $blocks = [];

        foreach ($spanning as $divider) {
            foreach ($perBand as $index => $bandLines) {
                $segment = array_values(array_filter(
                    $bandLines,
                    static fn (Line $line): bool => $line->top < $divider->top
                ));

                if ($segment === []) {
                    continue;
                }

                foreach ($this->classifyAll($this->groupBlocks($segment), $bodySize, $pageWidth) as $block) {
                    $blocks[] = $block;
                }

                $perBand[$index] = array_values(array_filter(
                    $bandLines,
                    static fn (Line $line): bool => $line->top >= $divider->top
                ));
            }

            $blocks[] = [
                'type' => 'text',
                'label' => TextItem::LABEL_SECTION,
                'level' => 1,
                'text' => $divider->text,
                'bbox' => $this->bbox([$divider]),
                'size' => $divider->size,
                'bold' => $divider->bold,
            ];
        }

        foreach ($perBand as $bandLines) {
            if ($bandLines === []) {
                continue;
            }

            foreach ($this->classifyAll($this->groupBlocks($bandLines), $bodySize, $pageWidth) as $block) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param list<array{left:float,right:float}> $bands
     */
    private function bandOf(Line $line, array $bands): int
    {
        $best = 0;
        $bestOverlap = -1.0;

        foreach ($bands as $index => $band) {
            $overlap = min($line->right(), $band['right']) - max($line->left, $band['left']);

            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $best = $index;
            }
        }

        return $best;
    }

    /**
     * @param list<Line> $lines
     *
     * @return list<list<Line>>
     */
    private function groupBlocks(array $lines): array
    {
        usort($lines, static function (Line $a, Line $b): int {
            return ($a->top <=> $b->top) ?: ($a->left <=> $b->left);
        });

        $blocks = [];
        /** @var list<Line> $current */
        $current = [];
        $previous = null;

        foreach ($lines as $line) {
            if ($previous === null) {
                $current[] = $line;
                $previous = $line;
                continue;
            }

            $gap = $line->top - $previous->bottom();
            $reference = max(1.0, ($line->height + $previous->height) / 2);
            // A PDF has no explicit paragraph marker: infer from geometry.
            // A small font-size change inside normal line spacing is an inline
            // run (bold/superscript), not a new paragraph; only a clear size
            // jump (>= 1.3x) or a larger vertical gap starts a new block.
            $sizeJump = $previous->size > 0 && $line->size > 0
                && (($line->size / $previous->size >= 1.3) || ($previous->size / $line->size >= 1.3));
            $overlap = min($line->right(), $previous->right()) - max($line->left, $previous->left);

            // A fully bold line is a title ("Điều 3. Thời hạn hợp tác"): the
            // bold run ends where the paragraph starts.
            $boldChange = $line->bold !== $previous->bold;

            // Normal line pitch is ~0-1pt extra; a paragraph gap is ~0.8x the
            // line height (measured 18-19pt for 22pt lines). 1.35x was too
            // high and merged separate paragraphs.
            if ($gap > 0.65 * $reference || $sizeJump || $overlap <= 0 || $boldChange) {
                $blocks[] = $current;
                $current = [$line];
            } else {
                $current[] = $line;
            }

            $previous = $line;
        }

        if ($current !== []) {
            $blocks[] = $current;
        }

        return $blocks;
    }

    /**
     * @param list<list<Line>> $blocks
     *
     * @return list<array<string,mixed>>
     */
    private function classifyAll(array $blocks, float $bodySize, float $pageWidth): array
    {
        $out = [];

        foreach ($blocks as $block) {
            $classified = $this->classify($block, $bodySize, $pageWidth);

            if ($classified !== null) {
                $out[] = $classified;
            }
        }

        return $out;
    }

    /**
     * @param list<Line> $block
     *
     * @return array<string,mixed>|null
     */
    private function classify(array $block, float $bodySize, float $pageWidth): ?array
    {
        $block = array_values(array_filter($block, static fn (Line $line): bool => $line->text !== ''));

        if ($block === []) {
            return null;
        }

        // Table of contents: dot-leader lines ("Entry ..... 12") must stay on
        // separate rows, as docling's layout model emits them (a 1-column
        // table). Joining them with spaces produced one giant paragraph.
        if ($this->options->tableStructure && $this->looksLikeToc($block)) {
            $rows = [];

            foreach ($block as $line) {
                $rows[] = [['t' => trim($line->text)]];
            }

            return ['type' => 'table', 'grid' => $rows, 'captions' => [], 'bbox' => $this->bbox($block)];
        }

        if ($this->options->tableStructure && count($block) >= 3) {
            $grid = $this->asTable($block, $pageWidth);

            if ($grid !== null) {
                return ['type' => 'table', 'grid' => $grid, 'captions' => [], 'bbox' => $this->bbox($block)];
            }
        }

        $text = $this->joinLines($block);

        if ($text === '') {
            return null;
        }

        $maxSize = 0.0;

        foreach ($block as $line) {
            $maxSize = max($maxSize, $line->size);
        }

        $size = $block[0]->size;

        // Lists come before headings: docling labels numbered clauses
        // ("1.", "1.2.", "a)") and bulleted lines as list_item, and a bare
        // marker such as "1." must never be promoted to a heading.
        $listItem = $this->asListItem($text);

        if ($listItem !== null) {
            return [
                'type' => 'text',
                'label' => TextItem::LABEL_LIST,
                'text' => $listItem,
                'bbox' => $this->bbox($block),
                'size' => $size,
                'bold' => $block[0]->bold,
            ];
        }

        $ratio = $bodySize > 0 ? $maxSize / $bodySize : 1.0;

        $length = mb_strlen($text);
        $startsUpper = preg_match('/^[\p{Lu}\p{N}]/u', $text) === 1;

        // A heading starts uppercase/digit. Long, slightly-larger lines that
        // start lowercase are paragraph continuations, not headings.
        // docling reports every section header at level 1, which its markdown
        // export writes as "## " - so we do the same instead of guessing
        // h1..h6 from the font ratio.
        $bigger = $ratio >= 1.12 && $length <= 160 && $startsUpper && ($ratio >= 1.35 || $length <= 90);
        // A bold line can be a title, but bold name lists and form labels exist
        // too - refineBoldTitles() demotes the ones that are followed by more
        // bold text instead of a body paragraph.
        $boldTitle = $block[0]->bold && $length <= 120 && $startsUpper;

        if ($bigger || $boldTitle || $this->looksUppercaseHeading($text)) {
            return [
                'type' => 'text',
                'label' => TextItem::LABEL_SECTION,
                'level' => 1,
                'text' => $text,
                'bbox' => $this->bbox($block),
                'size' => $size,
                'bold' => $boldTitle && !$bigger,
            ];
        }

        $family = strtolower($block[0]->font);

        if (str_contains($family, 'mono') || str_contains($family, 'courier')) {
            return ['type' => 'text', 'label' => TextItem::LABEL_CODE, 'text' => implode("\n", array_map(
                static fn (Line $line): string => $line->text,
                $block
            )), 'bbox' => $this->bbox($block), 'size' => $size, 'bold' => false];
        }

        return [
            'type' => 'text',
            'label' => TextItem::LABEL_PARAGRAPH,
            'text' => $text,
            'bbox' => $this->bbox($block),
            'size' => $size,
            'bold' => $block[0]->bold,
        ];
    }

    /**
     * Recognise a list item the way docling's layout model does: a bullet
     * glyph or an enumerator at the start of the paragraph. Bullets are
     * stripped (docling writes "- text"), enumerators are kept in the text
     * (docling writes "1. text" for enumerated items).
     */
    private function asListItem(string $text): ?string
    {
        if (preg_match('/^[•·▪◦⁃∙‣]\s*/u', $text) === 1) {
            $stripped = trim((string) preg_replace('/^[•·▪◦⁃∙‣]\s*/u', '', $text));

            return $stripped === '' ? null : $stripped;
        }

        if (preg_match('/^[-–—]\s+\S/u', $text) === 1) {
            $stripped = trim((string) preg_replace('/^[-–—]\s+/u', '', $text));

            return $stripped === '' ? null : $stripped;
        }

        // "1.", "1.2.", "1.2)", "a)", "đ." - a number alone ("20 MẪU ...")
        // is a heading, not an enumerator.
        if (preg_match('/^(?:\d+(?:\.\d+)+[.)]?|\d+[.)]|[a-zA-Zđ][.)])\s+\S/u', $text) === 1) {
            return $text;
        }

        return null;
    }

    /**
     * Uppercase short lines are section headers in docling's model even at
     * body size: form labels ("BÊN A :"), party names, contract clause titles.
     */
    private function looksUppercaseHeading(string $text): bool
    {
        if (mb_strlen($text) > 90) {
            return false;
        }

        $letters = (string) preg_replace('/[^\p{L}]/u', '', $text);
        $upper = (string) preg_replace('/[^\p{Lu}]/u', '', $text);

        if ($letters === '' || mb_strlen($upper) / mb_strlen($letters) < 0.8) {
            return false;
        }

        return preg_match('/[.:;!?…,]$/u', $text) !== 1
            || preg_match('/:$/u', $text) === 1;
    }

    /**
     * Axis-aligned bounding box of a set of lines, in PDF points (top-left
     * origin, matching poppler's coordinates). Omitted when there is no geometry.
     *
     * @param list<Line> $lines
     *
     * @return array{l:float,t:float,r:float,b:float,coord_origin:string}
     */
    private function bbox(array $lines): array
    {
        $left = INF;
        $top = INF;
        $right = -INF;
        $bottom = -INF;

        foreach ($lines as $line) {
            $left = min($left, $line->left);
            $top = min($top, $line->top);
            $right = max($right, $line->right());
            $bottom = max($bottom, $line->bottom());
        }

        return [
            'l' => round($left, 2),
            't' => round($top, 2),
            'r' => round($right, 2),
            'b' => round($bottom, 2),
            'coord_origin' => 'TOPLEFT',
        ];
    }

    /**
     * Merge paragraph blocks that continue the previous one: a block starting
     * lowercase/punctuation after an unterminated paragraph is a wrap, not a
     * heading or a new paragraph. Layout segmentation can split sentences when
     * a line uses a slightly larger font.
     *
     * @param list<array<string,mixed>> $blocks
     *
     * @return list<array<string,mixed>>
     */
    private function mergeContinuations(array $blocks): array
    {
        $out = [];
        $pendingMarker = null;

        foreach ($blocks as $block) {
            if (($block['type'] ?? '') !== 'text') {
                if ($pendingMarker !== null) {
                    $out[] = [
                        'type' => 'text',
                        'label' => TextItem::LABEL_LIST,
                        'text' => $pendingMarker,
                        'bbox' => $block['bbox'] ?? [],
                    ];
                    $pendingMarker = null;
                }

                $out[] = $block;
                continue;
            }

            $label = (string) ($block['label'] ?? TextItem::LABEL_PARAGRAPH);
            $text = trim((string) ($block['text'] ?? ''));

            // A bare enumerator ("1.") that the PDF puts on its own line
            // belongs to the next line: docling's list item carries the marker
            // with its text ("1. Luật sư ...").
            if ($text !== '' && preg_match('/^(?:\d+(?:\.\d+)*[.)]?|[a-zA-Zđ][.)])$/u', $text) === 1) {
                $pendingMarker = $text;

                continue;
            }

            if ($pendingMarker !== null && $text !== '') {
                $text = $pendingMarker . ' ' . $text;
                $label = TextItem::LABEL_LIST;
                $pendingMarker = null;
            }

            // A long heading that the PDF splits over two lines (the second
            // half often loses the bold run) stays one header, as docling's
            // layout model yields a single box for it.
            if ($out !== [] && $text !== '') {
                $last = count($out) - 1;
                $previous = $out[$last];
                $previousLabel = (string) ($previous['label'] ?? '');
                $previousText = rtrim((string) ($previous['text'] ?? ''));

                if (($previous['type'] ?? '') === 'text'
                    && $previousLabel === TextItem::LABEL_SECTION
                    && ($label === TextItem::LABEL_SECTION || $this->looksUppercaseHeading($text))
                    && !(($previous['bold'] ?? false) && ($block['bold'] ?? false))
                    && $previousText !== ''
                    && preg_match('/[.:;!?…]$/u', $previousText) !== 1
                    && preg_match('/[.:;!?…]$/u', $text) !== 1
                    && mb_strlen($previousText) + mb_strlen($text) <= 220
                    && (
                        abs((float) ($previous['size'] ?? 0) - (float) ($block['size'] ?? -1)) < 0.75
                        || ($this->looksUppercaseHeading($previousText) && $this->looksUppercaseHeading($text))
                    )
                ) {
                    $out[$last]['text'] = $previousText . ' ' . $text;

                    continue;
                }
            }

            $continuable = in_array($label, [
                TextItem::LABEL_PARAGRAPH,
                TextItem::LABEL_SECTION,
                TextItem::LABEL_TITLE,
                TextItem::LABEL_LIST,
            ], true);
            $looksContinued = preg_match('/^[\p{Ll}\)\]\(,;:]/u', $text) === 1
                || preg_match('/[;:]/u', $text) === 1;

            if ($continuable && $text !== '' && $looksContinued && $out !== []) {
                $last = count($out) - 1;
                $previous = $out[$last];
                $previousText = rtrim((string) ($previous['text'] ?? ''));
                $previousLabel = (string) ($previous['label'] ?? '');

                if (($previous['type'] ?? '') === 'text'
                    && in_array($previousLabel, [TextItem::LABEL_PARAGRAPH, TextItem::LABEL_LIST], true)
                    && preg_match('/[.!?…:;]$/u', $previousText) !== 1
                ) {
                    $out[$last]['text'] = $previousText
                        . ($this->preserveLineBreaks ? "  \n" : ' ')
                        . $text;

                    if (isset($previous['bbox'], $block['bbox'])) {
                        $out[$last]['bbox'] = [
                            'l' => min((float) $previous['bbox']['l'], (float) $block['bbox']['l']),
                            't' => min((float) $previous['bbox']['t'], (float) $block['bbox']['t']),
                            'r' => max((float) $previous['bbox']['r'], (float) $block['bbox']['r']),
                            'b' => max((float) $previous['bbox']['b'], (float) $block['bbox']['b']),
                            'coord_origin' => $previous['bbox']['coord_origin'] ?? 'TOPLEFT',
                        ];
                    }

                    continue;
                }
            }

            $out[] = $block;
        }

        if ($pendingMarker !== null) {
            $out[] = [
                'type' => 'text',
                'label' => TextItem::LABEL_LIST,
                'text' => $pendingMarker,
                'bbox' => [],
            ];
        }

        return $this->refineBoldTitles($out);
    }

    /**
     * A bold line is a title only when regular text follows it. Bold runs
     * (name lists, stacked form labels) are plain paragraphs, and docling's
     * layout model labels them that way too.
     *
     * @param list<array<string,mixed>> $blocks
     *
     * @return list<array<string,mixed>>
     */
    private function refineBoldTitles(array $blocks): array
    {
        $count = count($blocks);

        for ($index = 0; $index < $count; $index++) {
            if (($blocks[$index]['type'] ?? '') !== 'text'
                || empty($blocks[$index]['bold'])
                || ($blocks[$index]['label'] ?? '') !== TextItem::LABEL_SECTION
            ) {
                continue;
            }

            $next = $blocks[$index + 1] ?? null;
            $followedByBold = is_array($next)
                && ($next['type'] ?? '') === 'text'
                && !empty($next['bold']);

            if ($next === null || $followedByBold) {
                $blocks[$index]['label'] = TextItem::LABEL_PARAGRAPH;
                $blocks[$index]['level'] = 0;
                $blocks[$index]['bold'] = false;
            }
        }

        return $blocks;
    }

    /**
     * A block is a table of contents when most lines contain a dot leader.
     *
     * @param list<Line> $block
     */
    private function looksLikeToc(array $block): bool
    {
        if (count($block) < 8) {
            return false;
        }

        $matches = 0;

        foreach ($block as $line) {
            // Real TOC entries end with a page reference: ".... trang 03" or ".... 12".
            if (preg_match('/\.{5,}.*(?:trang\s*\d+|\d+)\s*$/iu', $line->text) === 1) {
                $matches++;
            }
        }

        return $matches >= max(6, (int) ceil(count($block) * 0.6));
    }

    /**
     * Table heuristic: consistent number of horizontally separated cells
     * across at least three lines.
     *
     * @param list<Line> $block
     *
     * @return list<list<array{t:string}>>|null
     */
    private function asTable(array $block, float $pageWidth): ?array
    {
        // Justified paragraph lines also contain double spaces. Real table
        // rows are short; long lines are prose, not a grid.
        $totalLength = 0;

        foreach ($block as $line) {
            $totalLength += mb_strlen($line->text);
        }

        if (($totalLength / max(1, count($block))) > 100) {
            return null;
        }

        $rows = [];
        $counts = [];

        foreach ($block as $line) {
            $cells = preg_split('/\s{2,}/u', $line->text) ?: [];

            if (count($cells) < 2) {
                return null;
            }

            $rows[] = $cells;
            $counts[count($cells)] = ($counts[count($cells)] ?? 0) + 1;
        }

        arsort($counts);
        $mode = (int) array_key_first($counts);
        $consistent = ($counts[$mode] ?? 0) / count($block);

        if ($mode < 2 || $consistent < 0.6 || count($block) < 3) {
            return null;
        }

        $grid = [];

        foreach ($rows as $cells) {
            if (count($cells) !== $mode) {
                continue;
            }

            $grid[] = array_map(static fn (string $cell): array => ['t' => trim($cell)], $cells);
        }

        if (count($grid) < 3) {
            return null;
        }

        // A "table" whose total width is tiny is more likely a bullet list.
        $width = 0.0;

        foreach ($block as $line) {
            $width = max($width, $line->width);
        }

        return $width >= 0.15 * $pageWidth ? $grid : null;
    }

    /**
     * @param list<Line> $block
     */
    private function joinLines(array $block): string
    {
        $text = '';

        foreach ($block as $index => $line) {
            $lineText = self::normalizeGlyphs(trim($line->text));

            if ($lineText === '') {
                continue;
            }

            if ($index === 0 || $text === '') {
                $text = $lineText;
                continue;
            }

            if (str_ends_with($text, '-') || str_ends_with($text, "\u{AD}")) {
                $text = rtrim($text, "-\u{AD}") . $lineText;
            } else {
                // Markdown treats a single newline as a space. Two trailing
                // spaces force a hard line break (rendered as <br>).
                $text .= ($this->preserveLineBreaks ? "  \n" : ' ') . $lineText;
            }
        }

        if ($this->preserveLineBreaks) {
            $lines = array_map(
                static fn (string $line): string => trim((string) preg_replace('/[ \t]+/u', ' ', $line)),
                explode("\n", $text)
            );

            return implode("  \n", array_values(array_filter(
                $lines,
                static fn (string $line): bool => $line !== ''
            )));
        }

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /**
     * docling's PDF backend normalises typographic quotes to ASCII; do the
     * same so markdown, JSON and plain text agree with the reference output.
     */
    private static function normalizeGlyphs(string $text): string
    {
        return strtr($text, [
            "\u{201C}" => '"',
            "\u{201D}" => '"',
            "\u{201E}" => '"',
            "\u{2018}" => "'",
            "\u{2019}" => "'",
            "\u{201B}" => "'",
        ]);
    }

}
