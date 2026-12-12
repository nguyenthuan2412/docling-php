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
        array $prov = []
    ): TextItem {
        $index = count($this->texts);
        $item = new TextItem('#/texts/' . $index, $text, $label, $level, $page, $prov);

        $this->texts[] = $item;
        $this->body[] = ['texts', $index];

        return $item;
    }

    /**
     * @param list<list<array{t:string,rs?:int,cs?:int}>> $grid
     * @param list<string>                                $captions
     */
    public function addTable(array $grid, array $captions = [], ?int $page = null): TableItem
    {
        $index = count($this->tables);
        $item = new TableItem('#/tables/' . $index, $grid, $captions, $page);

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
                $parts[] = $this->texts[$index]->text;
            } elseif ($collection === 'tables') {
                foreach ($this->tables[$index]->grid as $row) {
                    $parts[] = implode(' | ', array_map(
                        static fn (array $cell): string => trim($cell['t'] ?? ''),
                        $row
                    ));
                }
            }
        }

        return implode("\n", $parts);
    }

    public function markdown(): string
    {
        $blocks = [];

        foreach ($this->body as [$collection, $index]) {
            if ($collection === 'texts') {
                $block = $this->renderText($this->texts[$index]);
            } elseif ($collection === 'tables') {
                $block = $this->renderTable($this->tables[$index]);
            } else {
                $block = $this->renderPicture($this->pictures[$index]);
            }

            if ($block !== '') {
                $blocks[] = $block;
            }
        }

        return (string) preg_replace("/\n{3,}/", "\n\n", implode("\n\n", $blocks));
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
                return '- ' . $text;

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

        $width = $item->numCols();
        $rows = [];

        foreach ($item->grid as $row) {
            $cells = [];

            foreach ($row as $cell) {
                $cells[] = str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], trim($cell['t'] ?? ''));
            }

            $rows[] = '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |';
        }

        $separator = '| ' . implode(' | ', array_fill(0, max(1, $width), '---')) . ' |';

        array_splice($rows, 1, 0, [$separator]);

        $out = implode("\n", $rows);

        if ($item->captions !== []) {
            $out = '*' . implode(' ', $item->captions) . "*\n\n" . $out;
        }

        return $out;
    }

    private function renderPicture(PictureItem $item): string
    {
        $alt = trim(implode(' ', $item->captions));

        return $item->uri === '' ? '' : '![' . $alt . '](' . $item->uri . ')';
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

        $refs = [];

        foreach ($data['texts'] ?? [] as $index => $row) {
            $item = new TextItem(
                (string) ($row['self_ref'] ?? '#/texts/' . $index),
                (string) ($row['text'] ?? ''),
                (string) ($row['label'] ?? TextItem::LABEL_PARAGRAPH),
                (int) ($row['level'] ?? 0),
                isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null,
                is_array($row['prov'] ?? null) ? $row['prov'] : []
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
                isset($row['prov'][0]['page_no']) ? (int) $row['prov'][0]['page_no'] : null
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
