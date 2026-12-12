<?php

declare(strict_types=1);

namespace DoclingPhp;

use DoclingPhp\Document\PictureItem;
use DoclingPhp\Document\TableItem;
use DoclingPhp\Document\TextItem;

/**
 * In-memory representation of a converted document.
 *
 * Schema follows docling's DoclingDocument JSON: body children reference
 * entries in the flat "texts" / "tables" / "pictures" collections via $ref.
 *
 * Memory notes:
 *  - body is stored as [collection, index] tuples, not duplicated strings.
 *  - collections are plain arrays of small objects; no nested tree is built.
 *  - saveJson() streams to disk instead of materialising one huge string.
 */
final class DoclingDocument
{
    public const SCHEMA_NAME = 'DoclingDocument';
    public const SCHEMA_VERSION = '1.0.0';

    /** @var list<TextItem> */
    private array $texts = [];

    /** @var list<TableItem> */
    private array $tables = [];

    /** @var list<PictureItem> */
    private array $pictures = [];

    /** @var list<array{0:string,1:int}> reading order: [collection, index] */
    private array $body = [];

    /** @var array<int,array{page_no:int,size?:array{width:float,height:float},image?:string}> */
    private array $pages = [];

    /** @var list<array<string,mixed>> */
    private array $keyValues = [];

    /** @var list<array<string,mixed>> */
    private array $formItems = [];

    /** @var list<array<string,mixed>> */
    private array $furniture = [];

    /** @var array<string,mixed> */
    private array $meta = [];

    public function __construct(
        private string $name = 'document',
        private string $mimetype = 'application/octet-stream',
    ) {
    }

    public static function create(string $name, string $mimetype = 'application/octet-stream'): self
    {
        return new self($name, $mimetype);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function mimetype(): string
    {
        return $this->mimetype;
    }

    /**
     * @param mixed $value
     */
    public function withMeta(string $key, $value): self
    {
        $clone = clone $this;
        $clone->meta[$key] = $value;

        return $clone;
    }

    /**
     * @return array<string,mixed>
     */
    public function meta(): array
    {
        return $this->meta;
    }

    /**
     * @param array<string,mixed> $prov
     */
    public function addText(
        string $text,
        string $label = TextItem::LABEL_PARAGRAPH,
        int $level = 0,
        ?int $page = null,
        array $prov = [],
        ?float $confidence = null
    ): TextItem {
        $index = count($this->texts);
        $item = new TextItem('#/texts/' . $index, $text, $label, $level, $page, $prov, $confidence);

        $this->texts[] = $item;
        $this->body[] = ['texts', $index];

        return $item;
    }

    /**
     * @param list<list<array{t:string,rs?:int,cs?:int}>> $grid
     * @param list<string>                                $captions
     * @param array<string,mixed>                         $prov
     */
    public function addTable(array $grid, array $captions = [], ?int $page = null, array $prov = []): TableItem
    {
        $index = count($this->tables);
        $item = new TableItem('#/tables/' . $index, $grid, $captions, $page, $prov);

        $this->tables[] = $item;
        $this->body[] = ['tables', $index];

        return $item;
    }

    /**
     * @param list<string> $captions
     */
    public function addPicture(
        string $uri,
        array $captions = [],
        ?int $page = null,
        ?string $classification = null
    ): PictureItem {
        $index = count($this->pictures);
        $item = new PictureItem('#/pictures/' . $index, $uri, $captions, $page, $classification);

        $this->pictures[] = $item;
        $this->body[] = ['pictures', $index];

        return $item;
    }

    /**
     * @return list<TextItem>
     */
    public function texts(): array
    {
        return $this->texts;
    }

    /**
     * @return list<TableItem>
     */
    public function tables(): array
    {
        return $this->tables;
    }

    /**
     * @return list<PictureItem>
     */
    public function pictures(): array
    {
        return $this->pictures;
    }

    /**
     * @return list<array{0:string,1:int}>
     */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * Record page geometry (and optional rendered-image URI).
     */
    public function addPage(int $number, float $width = 0.0, float $height = 0.0, ?string $image = null): self
    {
        if ($number <= 0) {
            return $this;
        }

        $page = ['page_no' => $number];

        if ($width > 0 && $height > 0) {
            $page['size'] = ['width' => round($width, 2), 'height' => round($height, 2)];
        }

        if ($image !== null && $image !== '') {
            $page['image'] = $image;
        }

        $this->pages[$number] = $page;

        return $this;
    }

    /**
     * @return array<int,array{page_no:int,size?:array{width:float,height:float},image?:string}>
     */
    public function pages(): array
    {
        return $this->pages;
    }

    /**
     * @param array<string,mixed> $prov
     */
    public function addKeyValue(string $key, string $value, ?int $page = null, array $prov = []): self
    {
        $this->keyValues[] = [
            'self_ref' => '#/key_value_items/' . count($this->keyValues),
            'label' => 'key_value',
            'key' => $key,
            'value' => $value,
            'prov' => $prov !== [] ? $prov : ($page !== null ? [['page_no' => $page]] : []),
        ];

        return $this;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function keyValues(): array
    {
        return $this->keyValues;
    }

    /**
     * @param array<string,mixed> $prov
     */
    public function addFormItem(string $name, string $value, ?int $page = null, array $prov = []): self
    {
        $this->formItems[] = [
            'self_ref' => '#/form_items/' . count($this->formItems),
            'label' => 'form',
            'name' => $name,
            'value' => $value,
            'prov' => $prov !== [] ? $prov : ($page !== null ? [['page_no' => $page]] : []),
        ];

        return $this;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function formItems(): array
    {
        return $this->formItems;
    }

    /**
     * Record a repeated running header/footer (deduplicated by text).
     */
    public function addFurniture(string $text, ?int $page = null): self
    {
        foreach ($this->furniture as $existing) {
            if ((string) ($existing['text'] ?? '') === $text) {
                return $this;
            }
        }

        $this->furniture[] = [
            'self_ref' => '#/furniture/' . count($this->furniture),
            'label' => 'furniture',
            'text' => $text,
            'prov' => $page !== null ? [['page_no' => $page]] : [],
        ];

        return $this;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function furniture(): array
    {
        return $this->furniture;
    }

    /**
     * docling exports furniture as a map keyed by self_ref (unlike the list
     * collections), so mirror that shape in JSON.
     *
     * @return array<string,array<string,mixed>>
     */
    private function furnitureMap(): array
    {
        $map = [];

        foreach ($this->furniture as $item) {
            $ref = (string) ($item['self_ref'] ?? '#/furniture/' . count($map));
            $map[$ref] = $item;
        }

        return $map;
    }

    public function isEmpty(): bool
    {
        return $this->body === [];
    }

    public function charCount(): int
    {
        $total = 0;

        foreach ($this->texts as $item) {
            $total += strlen($item->text);
        }

        return $total;
    }

    public function pageCount(): int
    {
        $max = 0;

        foreach ($this->texts as $item) {
            if ($item->page !== null && $item->page > $max) {
                $max = $item->page;
            }
        }

        foreach ($this->tables as $item) {
            if ($item->page !== null && $item->page > $max) {
                $max = $item->page;
            }
        }

        foreach ($this->pictures as $item) {
            if ($item->page !== null && $item->page > $max) {
                $max = $item->page;
            }
        }

        return $max;
    }

    /**
     * Plain text export (no markup) - handy for search indexing.
     */
    public function plainText(): string
    {
        $parts = [];

        foreach ($this->body as [$collection, $index]) {
            if ($collection === 'texts') {
                // Drop Markdown hard-break trailing spaces; keep the newlines.
                $parts[] = str_replace("  \n", "\n", $this->texts[$index]->text);
            } elseif ($collection === 'tables') {
                $rows = [];

                foreach ($this->tables[$index]->grid as $row) {
                    $rows[] = implode(' | ', array_map(
                        static fn (array $cell): string => trim($cell['t'] ?? ''),
                        $row
                    ));
                }

                $parts[] = implode("\n", $rows);
            }
        }

        foreach ($this->keyValues as $item) {
            $parts[] = (string) ($item['key'] ?? '') . ': ' . (string) ($item['value'] ?? '');
        }

        foreach ($this->formItems as $item) {
            $parts[] = (string) ($item['name'] ?? '') . ': ' . (string) ($item['value'] ?? '');
        }

        // Blank line between blocks (paragraphs/tables), single newline inside.
        return implode("\n\n", array_values(array_filter(
            $parts,
            static fn (string $part): bool => trim($part) !== ''
        )));
    }

    public function markdown(): string
    {
        /** @var list<array{0:string,1:bool}> rendered block + "is a list item" */
        $blocks = [];

        foreach ($this->body as [$collection, $index]) {
            $isList = false;

            if ($collection === 'texts') {
                $item = $this->texts[$index];
                $isList = $item->label === TextItem::LABEL_LIST;
                $block = $this->renderText($item);
            } elseif ($collection === 'tables') {
                $block = $this->renderTable($this->tables[$index]);
            } else {
                $block = $this->renderPicture($this->pictures[$index]);
            }

            if ($block !== '') {
                $blocks[] = [$block, $isList];
            }
        }

        foreach ($this->keyValues as $item) {
            $blocks[] = ['**' . (string) ($item['key'] ?? '') . '**: ' . (string) ($item['value'] ?? ''), false];
        }

        foreach ($this->formItems as $item) {
            $blocks[] = ['**' . (string) ($item['name'] ?? '') . '**: ' . (string) ($item['value'] ?? ''), false];
        }

        // docling writes consecutive list items on consecutive lines; every
        // other pair of blocks is separated by a blank line.
        $out = '';
        $previousList = false;

        foreach ($blocks as [$block, $isList]) {
            $out .= $out === '' ? $block : ($isList && $previousList ? "\n" : "\n\n") . $block;
            $previousList = $isList;
        }

        return (string) preg_replace("/\n{3,}/", "\n\n", $out);
    }

    private function renderText(TextItem $item): string
    {
        $text = trim($item->text);

        if ($text === '') {
            return '';
        }

        switch ($item->label) {
            case TextItem::LABEL_TITLE:
                $level = min(6, max(1, $item->level > 0 ? $item->level : 1));

                return str_repeat('#', $level) . ' ' . $text;

            case TextItem::LABEL_SECTION:
                $level = min(6, max(1, ($item->level > 0 ? $item->level : 1) + 1));

                return str_repeat('#', $level) . ' ' . $text;

            case TextItem::LABEL_LIST:
                // docling's markdown export keeps an enumerated marker in the
                // text ("1. Item") and prefixes plain bullets with "- ".
                return preg_match('/^\d+(?:\.\d+)*[.)]?\s/u', $text) === 1
                    ? $text
                    : '- ' . $text;

            case TextItem::LABEL_CODE:
                return "```\n" . $item->text . "\n```";

            case TextItem::LABEL_FORMULA:
                return "$$\n" . $text . "\n$$";

            case TextItem::LABEL_CAPTION:
                return '_' . $text . '_';

            default:
                return $text;
        }
    }

    private function renderTable(TableItem $item): string
    {
        if ($item->isEmpty()) {
            return '';
        }

        $width = max(1, $item->numCols());
        $grid = [];

        foreach ($item->grid as $row) {
            $cells = [];

            foreach ($row as $cell) {
                $cells[] = str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], trim($cell['t'] ?? ''));
            }

            $grid[] = array_pad($cells, $width, '');
        }

        // docling pads every cell up to its column width and draws the
        // separator with one dash per character, so that every line of the
        // table has exactly the same length.
        $widths = array_fill(0, $width, 0);

        foreach ($grid as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index], mb_strlen($cell));
            }
        }

        $rows = [];

        foreach ($grid as $row) {
            $cells = [];

            foreach ($row as $index => $cell) {
                $cells[] = $cell . str_repeat(' ', $widths[$index] - mb_strlen($cell));
            }

            $rows[] = '| ' . implode(' | ', $cells) . ' |';
        }

        $separator = '|' . implode('|', array_map(
            static fn (int $column): string => str_repeat('-', $column + 2),
            $widths
        )) . '|';

        array_splice($rows, 1, 0, [$separator]);

        $out = implode("\n", $rows);

        if ($item->captions !== []) {
            $out = '*' . implode(' ', $item->captions) . "*\n\n" . $out;
        }

        return $out;
    }

    private function renderPicture(PictureItem $item): string
    {
        // docling's markdown export always writes a placeholder, whether or
        // not the image bytes were extracted.
        return '<!-- image -->';
    }

    /**
     * Semantic HTML export (fragment-free, complete document).
     */
    public function toHtml(): string
    {
        $parts = [];
        $list = [];

        $flushList = function () use (&$list, &$parts): void {
            if ($list === []) {
                return;
            }

            $items = array_map(
                static fn (string $text): string => '<li>' . self::escapeHtml($text) . '</li>',
                $list
            );
            $parts[] = '<ul>' . implode('', $items) . '</ul>';
            $list = [];
        };

        foreach ($this->body as [$collection, $index]) {
            if ($collection === 'texts') {
                $item = $this->texts[$index];

                if ($item->label === TextItem::LABEL_LIST) {
                    $list[] = trim($item->text);
                    continue;
                }

                $flushList();
                $parts[] = $this->renderTextHtml($item);
            } elseif ($collection === 'tables') {
                $flushList();
                $parts[] = $this->renderTableHtml($this->tables[$index]);
            } else {
                $flushList();
                $parts[] = $this->renderPictureHtml($this->pictures[$index]);
            }
        }

        $flushList();

        if ($this->keyValues !== []) {
            $definitions = [];

            foreach ($this->keyValues as $item) {
                $definitions[] = '<dt>' . self::escapeHtml((string) ($item['key'] ?? '')) . '</dt>'
                    . '<dd>' . self::escapeHtml((string) ($item['value'] ?? '')) . '</dd>';
            }

            $parts[] = '<dl class="key-values">' . implode('', $definitions) . '</dl>';
        }

        if ($this->formItems !== []) {
            $rows = ['<table class="form-items"><tbody>'];

            foreach ($this->formItems as $item) {
                $rows[] = '<tr><th>' . self::escapeHtml((string) ($item['name'] ?? '')) . '</th><td>'
                    . self::escapeHtml((string) ($item['value'] ?? '')) . '</td></tr>';
            }

            $rows[] = '</tbody></table>';
            $parts[] = implode('', $rows);
        }

        $body = implode("\n", array_filter($parts, static fn (string $part): bool => $part !== ''));

        return "<!DOCTYPE html>\n<html lang=\"und\">\n<head>\n<meta charset=\"utf-8\">\n"
            . '<title>' . self::escapeHtml($this->name) . "</title>\n</head>\n<body>\n<main>\n"
            . $body . "\n</main>\n</body>\n</html>\n";
    }

    public function saveHtml(string $path): void
    {
        if (file_put_contents($path, $this->toHtml()) === false) {
            throw new Exception\ConversionException(sprintf('Cannot write "%s".', $path));
        }
    }

    private function renderTextHtml(TextItem $item): string
    {
        $text = trim($item->text);

        if ($text === '') {
            return '';
        }

        $safe = self::escapeHtml($text);

        switch ($item->label) {
            case TextItem::LABEL_TITLE:
            case TextItem::LABEL_SECTION:
                $level = min(6, max(1, ($item->level > 0 ? $item->level : 1) + ($item->label === TextItem::LABEL_SECTION ? 1 : 0)));

                return "<h{$level}>{$safe}</h{$level}>";

            case TextItem::LABEL_CODE:
                return '<pre><code>' . self::escapeHtml($item->text) . '</code></pre>';

            case TextItem::LABEL_FORMULA:
                return '<div class="formula">' . $safe . '</div>';

            case TextItem::LABEL_CAPTION:
                return '<p class="caption">' . $safe . '</p>';

            case TextItem::LABEL_FOOTNOTE:
                return '<p class="footnote">' . $safe . '</p>';

            case TextItem::LABEL_REFERENCE:
                return '<p class="reference">' . $safe . '</p>';

            default:
                return '<p>' . $safe . '</p>';
        }
    }

    private function renderTableHtml(TableItem $item): string
    {
        if ($item->isEmpty()) {
            return '';
        }

        $rows = $item->grid;
        $html = ['<table>'];

        $header = array_shift($rows);

        if ($header !== null) {
            $html[] = '<thead><tr>';

            foreach ($header as $cell) {
                $html[] = '<th>' . self::escapeHtml(trim($cell['t'] ?? '')) . '</th>';
            }

            $html[] = '</tr></thead>';
        }

        $html[] = '<tbody>';

        foreach ($rows as $row) {
            $html[] = '<tr>';

            foreach ($row as $cell) {
                $attributes = '';
                $rowspan = (int) ($cell['rs'] ?? 1);
                $colspan = (int) ($cell['cs'] ?? 1);

                if ($rowspan > 1) {
                    $attributes .= ' rowspan="' . $rowspan . '"';
                }

                if ($colspan > 1) {
                    $attributes .= ' colspan="' . $colspan . '"';
                }

                $html[] = '<td' . $attributes . '>' . self::escapeHtml(trim($cell['t'] ?? '')) . '</td>';
            }

            $html[] = '</tr>';
        }

        $html[] = '</tbody></table>';
        $table = implode('', $html);

        if ($item->captions !== []) {
            return '<figure>' . $table . '<figcaption>'
                . self::escapeHtml(implode(' ', $item->captions)) . '</figcaption></figure>';
        }

        return $table;
    }

    private function renderPictureHtml(PictureItem $item): string
    {
        if ($item->uri === '') {
            return '';
        }

        $alt = self::escapeHtml(implode(' ', $item->captions));
        $image = '<img src="' . self::escapeHtml($item->uri) . '" alt="' . $alt . '">';

        if ($item->captions !== []) {
            return '<figure>' . $image . '<figcaption>' . $alt . '</figcaption></figure>';
        }

        return $image;
    }

    /**
     * DocTags export - docling's compact tag stream, with location tokens taken
     * from provenance bounding boxes when present.
     */
    public function toDocTags(): string
    {
        $lines = [];

        foreach ($this->body as [$collection, $index]) {
            if ($collection === 'texts') {
                $item = $this->texts[$index];
                $text = trim($item->text);

                if ($text === '') {
                    continue;
                }

                $tag = match ($item->label) {
                    TextItem::LABEL_TITLE => 'title',
                    TextItem::LABEL_SECTION => 'section_header',
                    TextItem::LABEL_LIST => 'list',
                    TextItem::LABEL_CAPTION => 'caption',
                    TextItem::LABEL_FOOTNOTE => 'footnote',
                    TextItem::LABEL_CODE => 'code',
                    TextItem::LABEL_FORMULA => 'formula',
                    TextItem::LABEL_REFERENCE => 'reference',
                    default => 'text',
                };

                $lines[] = self::docTagsLocation($item->prov)
                    . '<' . $tag . '>' . self::escapeDocTags($text) . '</' . $tag . '>';
            } elseif ($collection === 'tables') {
                $item = $this->tables[$index];
                $rows = [];

                foreach ($item->grid as $row) {
                    $cells = array_map(
                        static fn (array $cell): string => '<cell>'
                            . self::escapeDocTags(trim($cell['t'] ?? '')) . '</cell>',
                        $row
                    );
                    $rows[] = '<row>' . implode('', $cells) . '</row>';
                }

                $lines[] = self::docTagsLocation($item->prov) . '<table>' . implode('', $rows) . '</table>';
            } else {
                $item = $this->pictures[$index];
                $lines[] = '<picture><caption>'
                    . self::escapeDocTags(trim(implode(' ', $item->captions)))
                    . '</caption><uri>' . self::escapeDocTags($item->uri) . '</uri></picture>';
            }
        }

        foreach ($this->keyValues as $item) {
            $lines[] = '<key_value><key>' . self::escapeDocTags((string) ($item['key'] ?? ''))
                . '</key><value>' . self::escapeDocTags((string) ($item['value'] ?? '')) . '</value></key_value>';
        }

        foreach ($this->formItems as $item) {
            $lines[] = '<form_item><name>' . self::escapeDocTags((string) ($item['name'] ?? ''))
                . '</name><value>' . self::escapeDocTags((string) ($item['value'] ?? '')) . '</value></form_item>';
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    public function saveDocTags(string $path): void
    {
        if (file_put_contents($path, $this->toDocTags()) === false) {
            throw new Exception\ConversionException(sprintf('Cannot write "%s".', $path));
        }
    }

    /**
     * RAG-ready chunks, delegated to Support\Chunker.
     *
     * @return list<array{text:string,page:?int,pages:list<int>,headings:list<string>,refs:list<string>}>
     */
    public function chunks(int $maxChars = 2000, int $overlap = 0, int $minChars = 0, ?callable $measure = null): array
    {
        return (new \DoclingPhp\Support\Chunker($maxChars, $overlap, $minChars, $measure))->chunk($this);
    }

    /**
     * @param array<string,mixed> $prov
     */
    private static function docTagsLocation(array $prov): string
    {
        $bbox = $prov[0]['bbox'] ?? null;

        if (!is_array($bbox)) {
            return '';
        }

        return sprintf(
            '<loc_%d><loc_%d><loc_%d><loc_%d>',
            (int) round((float) ($bbox['l'] ?? 0)),
            (int) round((float) ($bbox['t'] ?? 0)),
            (int) round((float) ($bbox['r'] ?? 0)),
            (int) round((float) ($bbox['b'] ?? 0))
        );
    }

    private static function escapeDocTags(string $value): string
    {
        return str_replace(
            ['&', '<', '>'],
            ['&' . 'amp;', '&' . 'lt;', '&' . 'gt;'],
            $value
        );
    }

    private static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Section groups derived from headings: each heading opens a group whose
     * children are the body refs until the next heading of same/higher level.
     * Mirrors docling's `groups` closely enough for navigation.
     *
     * @return list<array<string,mixed>>
     */
    private function buildGroups(): array
    {
        $groups = [];
        /** @var list<array{index:int,level:int}> $stack */
        $stack = [];

        foreach ($this->body as [$collection, $index]) {
            $ref = match ($collection) {
                'texts' => $this->texts[$index]->selfRef,
                'tables' => $this->tables[$index]->selfRef,
                default => $this->pictures[$index]->selfRef,
            };

            $isHeading = $collection === 'texts'
                && ($this->texts[$index]->label === TextItem::LABEL_TITLE
                    || $this->texts[$index]->label === TextItem::LABEL_SECTION);

            if ($isHeading) {
                $item = $this->texts[$index];
                $level = max(1, min(6, $item->level > 0 ? $item->level : 1));

                while ($stack !== [] && $stack[count($stack) - 1]['level'] >= $level) {
                    array_pop($stack);
                }

                foreach ($stack as $open) {
                    $groups[$open['index']]['children'][] = $ref;
                }

                $parent = $stack === []
                    ? null
                    : $groups[$stack[count($stack) - 1]['index']]['self_ref'];

                $groups[] = [
                    'self_ref' => '#/groups/' . count($groups),
                    'label' => 'section',
                    'name' => $item->text,
                    'level' => $level,
                    'parent' => $parent,
                    'children' => [],
                ];
                $stack[] = ['index' => count($groups) - 1, 'level' => $level];

                continue;
            }

            foreach ($stack as $open) {
                $groups[$open['index']]['children'][] = $ref;
            }
        }

        return $groups;
    }

    /**
     * LaTeX export (article class, GraphicX for figures).
     */
    public function toLatex(): string
    {
        $parts = [];
        $list = [];

        $flushList = function () use (&$list, &$parts): void {
            if ($list === []) {
                return;
            }

            $items = array_map(
                static fn (string $text): string => '  \\item ' . self::escapeLatex($text),
                $list
            );
            $parts[] = "\\begin{itemize}\n" . implode("\n", $items) . "\n\\end{itemize}";
            $list = [];
        };

        foreach ($this->body as [$collection, $index]) {
            if ($collection === 'texts') {
                $item = $this->texts[$index];

                if ($item->label === TextItem::LABEL_LIST) {
                    $list[] = trim($item->text);
                    continue;
                }

                $flushList();
                $parts[] = $this->renderTextLatex($item);
            } elseif ($collection === 'tables') {
                $flushList();
                $parts[] = $this->renderTableLatex($this->tables[$index]);
            } else {
                $flushList();
                $parts[] = $this->renderPictureLatex($this->pictures[$index]);
            }
        }

        $flushList();

        foreach ($this->keyValues as $item) {
            $parts[] = '\\textbf{' . self::escapeLatex((string) ($item['key'] ?? '')) . '}: '
                . self::escapeLatex((string) ($item['value'] ?? ''));
        }

        foreach ($this->formItems as $item) {
            $parts[] = '\\textbf{' . self::escapeLatex((string) ($item['name'] ?? '')) . '}: '
                . self::escapeLatex((string) ($item['value'] ?? ''));
        }

        $body = implode("\n\n", array_filter($parts, static fn (string $part): bool => $part !== ''));

        return "\\documentclass{article}\n\\usepackage[utf8]{inputenc}\n\\usepackage{graphicx}\n"
            . "\\usepackage{hyperref}\n\\begin{document}\n\n" . $body . "\n\n\\end{document}\n";
    }

    public function saveLatex(string $path): void
    {
        if (file_put_contents($path, $this->toLatex()) === false) {
            throw new Exception\ConversionException(sprintf('Cannot write "%s".', $path));
        }
    }

    private function renderTextLatex(TextItem $item): string
    {
        $text = trim($item->text);

        if ($text === '') {
            return '';
        }

        switch ($item->label) {
            case TextItem::LABEL_TITLE:
            case TextItem::LABEL_SECTION:
                $level = max(1, $item->level > 0 ? $item->level : 1);

                if ($item->label === TextItem::LABEL_SECTION) {
                    $level++;
                }

                $level = min(4, $level);
                $command = $level <= 1 ? 'section' : ($level === 2 ? 'subsection' : ($level === 3 ? 'subsubsection' : 'paragraph'));

                return '\\' . $command . '{' . self::escapeLatex($text) . '}';

            case TextItem::LABEL_CODE:
                return "\\begin{verbatim}\n" . $item->text . "\n\\end{verbatim}";

            case TextItem::LABEL_FORMULA:
                return '\\[' . $text . '\\]';

            case TextItem::LABEL_CAPTION:
                return '\\textit{' . self::escapeLatex($text) . '}';

            default:
                return self::escapeLatex($text);
        }
    }

    private function renderTableLatex(TableItem $item): string
    {
        if ($item->isEmpty()) {
            return '';
        }

        $columns = max(1, $item->numCols());
        $rows = [];

        foreach ($item->grid as $row) {
            $cells = [];

            for ($column = 0; $column < $columns; $column++) {
                $cells[] = self::escapeLatex(trim($row[$column]['t'] ?? ''));
            }

            $rows[] = implode(' & ', $cells) . ' \\\\';
        }

        $table = "\\begin{tabular}{" . str_repeat('l', $columns) . "}\n"
            . implode("\n", $rows) . "\n\\end{tabular}";

        if ($item->captions !== []) {
            return "\\begin{table}[h]\n\\centering\n" . $table
                . "\n\\caption{" . self::escapeLatex(implode(' ', $item->captions)) . "}\n\\end{table}";
        }

        return $table;
    }

    private function renderPictureLatex(PictureItem $item): string
    {
        if ($item->uri === '') {
            return '';
        }

        $figure = "\\begin{figure}[h]\n\\centering\n"
            . '\\includegraphics[width=\\linewidth]{' . self::escapeLatex($item->uri) . '}';

        if ($item->captions !== []) {
            $figure .= "\n\\caption{" . self::escapeLatex(implode(' ', $item->captions)) . '}';
        }

        return $figure . "\n\\end{figure}";
    }

    private static function escapeLatex(string $value): string
    {
        // strtr() is single-pass: inserted control sequences are not re-scanned,
        // so "{" inside "\textbackslash{}" is not escaped again.
        return strtr($value, [
            '\\' => '\\textbackslash{}',
            '&' => '\\&',
            '%' => '\\%',
            '$' => '\\$',
            '#' => '\\#',
            '_' => '\\_',
            '{' => '\\{',
            '}' => '\\}',
            '~' => '\\textasciitilde{}',
            '^' => '\\textasciicircum{}',
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $children = [];

        foreach ($this->body as [$collection, $index]) {
            $children[] = ['$ref' => match ($collection) {
                'texts' => $this->texts[$index]->selfRef,
                'tables' => $this->tables[$index]->selfRef,
                default => $this->pictures[$index]->selfRef,
            }];
        }

        $out = [
            'schema_name' => self::SCHEMA_NAME,
            'version' => self::SCHEMA_VERSION,
            'name' => $this->name,
            'origin' => [
                'filename' => $this->name,
                'mimetype' => $this->mimetype,
            ],
            'body' => [
                'self_ref' => '#/body',
                'children' => $children,
            ],
            'texts' => array_map(static fn (TextItem $i): array => $i->toArray(), $this->texts),
            'tables' => array_map(static fn (TableItem $i): array => $i->toArray(), $this->tables),
            'pictures' => array_map(static fn (PictureItem $i): array => $i->toArray(), $this->pictures),
        ];

        if ($this->pages !== []) {
            $out['pages'] = $this->pages;
        }

        $groups = $this->buildGroups();

        if ($groups !== []) {
            $out['groups'] = $groups;
        }

        if ($this->keyValues !== []) {
            $out['key_value_items'] = $this->keyValues;
        }

        if ($this->formItems !== []) {
            $out['form_items'] = $this->formItems;
        }

        if ($this->furniture !== []) {
            $out['furniture'] = $this->furnitureMap();
        }

        if ($this->meta !== []) {
            $out['metadata'] = $this->meta;
        }

        return $out;
    }

    public function toJson(int $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): string
    {
        return (string) json_encode($this->toArray(), $flags | JSON_THROW_ON_ERROR);
    }

    /**
     * Streaming JSON writer: never builds the whole document as one string,
     * so peak memory stays close to the in-memory model size.
     */
    public function saveJson(string $path): void
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new Exception\ConversionException(sprintf('Cannot open "%s" for writing.', $path));
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        try {
            fwrite($handle, '{"schema_name":"' . self::SCHEMA_NAME . '","version":"' . self::SCHEMA_VERSION . '",');
            fwrite($handle, '"name":' . json_encode($this->name, $flags) . ',');
            fwrite($handle, '"origin":' . json_encode([
                'filename' => $this->name,
                'mimetype' => $this->mimetype,
            ], $flags) . ',');

            if ($this->pages !== []) {
                fwrite($handle, '"pages":' . json_encode((object) $this->pages, $flags) . ',');
            }

            $children = [];

            foreach ($this->body as [$collection, $index]) {
                $children[] = ['$ref' => match ($collection) {
                    'texts' => $this->texts[$index]->selfRef,
                    'tables' => $this->tables[$index]->selfRef,
                    default => $this->pictures[$index]->selfRef,
                }];
            }

            fwrite($handle, '"body":{"self_ref":"#/body","children":' . json_encode($children, $flags) . '},');

            $this->streamCollection($handle, 'texts', $this->texts, $flags);
            fwrite($handle, ',');
            $this->streamCollection($handle, 'tables', $this->tables, $flags);
            fwrite($handle, ',');
            $this->streamCollection($handle, 'pictures', $this->pictures, $flags);

            $groups = $this->buildGroups();

            if ($groups !== []) {
                fwrite($handle, ',"groups":' . json_encode($groups, $flags));
            }

            if ($this->keyValues !== []) {
                fwrite($handle, ',"key_value_items":' . json_encode($this->keyValues, $flags));
            }

            if ($this->formItems !== []) {
                fwrite($handle, ',"form_items":' . json_encode($this->formItems, $flags));
            }

            if ($this->furniture !== []) {
                fwrite($handle, ',"furniture":' . json_encode($this->furnitureMap(), $flags));
            }

            if ($this->meta !== []) {
                fwrite($handle, ',"metadata":' . json_encode($this->meta, $flags));
            }

            fwrite($handle, '}');
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource                $handle
     * @param list<object>            $items
     */
    private function streamCollection($handle, string $key, array $items, int $flags): void
    {
        fwrite($handle, '"' . $key . '":[');

        $first = true;

        foreach ($items as $item) {
            if (!$first) {
                fwrite($handle, ',');
            }

            $first = false;
            fwrite($handle, json_encode($item->toArray(), $flags));
        }

        fwrite($handle, ']');
    }

    public function saveMarkdown(string $path): void
    {
        if (file_put_contents($path, $this->markdown()) === false) {
            throw new Exception\ConversionException(sprintf('Cannot write "%s".', $path));
        }
    }

    /**
     * Rehydrate a document produced by docling / docling-serve / this library.
     *
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $doc = new self(
            (string) ($data['name'] ?? 'document'),
            (string) ($data['origin']['mimetype'] ?? 'application/octet-stream')
        );

        if (isset($data['metadata']) && is_array($data['metadata'])) {
            $doc->meta = $data['metadata'];
        }

        foreach ($data['pages'] ?? [] as $key => $row) {
            if (!is_array($row)) {
                continue;
            }

            $doc->addPage(
                (int) ($row['page_no'] ?? (is_int($key) ? $key : 0)),
                (float) ($row['size']['width'] ?? 0.0),
                (float) ($row['size']['height'] ?? 0.0),
                isset($row['image']) ? (string) $row['image'] : null
            );
        }

        foreach ($data['key_value_items'] ?? [] as $row) {
            if (is_array($row)) {
                $doc->addKeyValue(
                    (string) ($row['key'] ?? ''),
                    (string) ($row['value'] ?? ''),
                    isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                    is_array($row['prov'] ?? null) ? $row['prov'] : []
                );
            }
        }

        foreach ($data['form_items'] ?? [] as $row) {
            if (is_array($row)) {
                $doc->addFormItem(
                    (string) ($row['name'] ?? ''),
                    (string) ($row['value'] ?? ''),
                    isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                    is_array($row['prov'] ?? null) ? $row['prov'] : []
                );
            }
        }

        foreach ($data['furniture'] ?? [] as $row) {
            if (is_array($row)) {
                $doc->addFurniture(
                    (string) ($row['text'] ?? ''),
                    isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null
                );
            }
        }

        $refs = [];

        foreach ($data['texts'] ?? [] as $index => $row) {
            $item = new TextItem(
                (string) ($row['self_ref'] ?? '#/texts/' . $index),
                (string) ($row['text'] ?? ''),
                (string) ($row['label'] ?? TextItem::LABEL_PARAGRAPH),
                (int) ($row['level'] ?? 0),
                isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                is_array($row['prov'] ?? null) ? $row['prov'] : [],
                isset($row['confidence']) && is_numeric($row['confidence']) ? (float) $row['confidence'] : null
            );

            $doc->texts[] = $item;
            $refs[$item->selfRef] = ['texts', count($doc->texts) - 1];
        }

        foreach ($data['tables'] ?? [] as $index => $row) {
            $grid = [];

            foreach ($row['data']['grid'] ?? [] as $gridRow) {
                $cells = [];

                foreach ($gridRow as $cell) {
                    $cells[] = [
                        't' => (string) ($cell['text'] ?? ''),
                        'rs' => (int) ($cell['row_span'] ?? 1),
                        'cs' => (int) ($cell['col_span'] ?? 1),
                    ];
                }

                $grid[] = $cells;
            }

            $captions = [];

            foreach ($row['captions'] ?? [] as $caption) {
                $captions[] = (string) ($caption['text'] ?? '');
            }

            $item = new TableItem(
                (string) ($row['self_ref'] ?? '#/tables/' . $index),
                $grid,
                $captions,
                isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                is_array($row['prov'] ?? null) ? $row['prov'] : []
            );

            $doc->tables[] = $item;
            $refs[$item->selfRef] = ['tables', count($doc->tables) - 1];
        }

        foreach ($data['pictures'] ?? [] as $index => $row) {
            $captions = [];

            foreach ($row['captions'] ?? [] as $caption) {
                $captions[] = (string) ($caption['text'] ?? '');
            }

            $item = new PictureItem(
                (string) ($row['self_ref'] ?? '#/pictures/' . $index),
                (string) ($row['image']['uri'] ?? ''),
                $captions,
                isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                isset($row['classification']) ? (string) $row['classification'] : null
            );

            $doc->pictures[] = $item;
            $refs[$item->selfRef] = ['pictures', count($doc->pictures) - 1];
        }

        foreach ($data['body']['children'] ?? [] as $child) {
            $ref = (string) ($child['$ref'] ?? '');

            if (isset($refs[$ref])) {
                $doc->body[] = $refs[$ref];
            }
        }

        if ($doc->body === []) {
            foreach ([['texts', count($doc->texts)], ['tables', count($doc->tables)], ['pictures', count($doc->pictures)]] as [$collection, $count]) {
                for ($i = 0; $i < $count; $i++) {
                    $doc->body[] = [$collection, $i];
                }
            }
        }

        return $doc;
    }

    public function __toString(): string
    {
        return $this->markdown();
    }
}
