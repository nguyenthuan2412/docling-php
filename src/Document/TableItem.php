<?php

declare(strict_types=1);

namespace DoclingPhp\Document;

/**
 * A table extracted from the document.
 *
 * Cells are plain arrays (['t' => text, 'rs' => rowspan, 'cs' => colspan])
 * instead of objects - that is roughly 10x cheaper per cell and matters on
 * documents with thousands of table cells.
 */
final class TableItem
{
    /**
     * @param list<list<array{t:string,rs?:int,cs?:int}>> $grid
     * @param list<string>                                $captions
     * @param array<string,mixed>                         $prov
     */
    public function __construct(
        public readonly string $selfRef,
        public readonly array $grid,
        public readonly array $captions = [],
        public readonly ?int $page = null,
        public readonly array $prov = [],
    ) {
    }

    public function numRows(): int
    {
        return count($this->grid);
    }

    public function numCols(): int
    {
        $max = 0;

        foreach ($this->grid as $row) {
            $count = count($row);

            if ($count > $max) {
                $max = $count;
            }
        }

        return $max;
    }

    public function isEmpty(): bool
    {
        return $this->grid === [];
    }

    /**
     * Flat, header-aware representation - what you usually feed an LLM or a
     * vector store instead of the nested grid.
     *
     * @return list<array<string,string>>
     */
    public function toRecords(): array
    {
        if ($this->grid === []) {
            return [];
        }

        $header = array_map(
            static fn (array $cell): string => trim($cell['t'] ?? ''),
            $this->grid[0]
        );

        $records = [];

        foreach (array_slice($this->grid, 1) as $row) {
            $record = [];

            foreach ($row as $index => $cell) {
                $key = $header[$index] ?? ('col_' . $index);
                $record[$key] = trim($cell['t'] ?? '');
            }

            $records[] = $record;
        }

        return $records;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $grid = [];

        foreach ($this->grid as $row) {
            $outRow = [];

            foreach ($row as $cell) {
                $outRow[] = [
                    'text' => $cell['t'] ?? '',
                    'row_span' => $cell['rs'] ?? 1,
                    'col_span' => $cell['cs'] ?? 1,
                ];
            }

            $grid[] = $outRow;
        }

        $out = [
            'self_ref' => $this->selfRef,
            'label' => 'table',
            'data' => [
                'num_rows' => $this->numRows(),
                'num_cols' => $this->numCols(),
                'grid' => $grid,
            ],
            'captions' => array_map(
                static fn (string $caption): array => ['text' => $caption],
                $this->captions
            ),
        ];

        if ($this->prov !== []) {
            $out['prov'] = $this->prov;
        } elseif ($this->page !== null) {
            $out['prov'] = [['page_no' => $this->page]];
        }

        return $out;
    }
}
