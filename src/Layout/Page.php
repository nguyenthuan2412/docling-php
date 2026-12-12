<?php

declare(strict_types=1);

namespace DoclingPhp\Layout;

/**
 * A single PDF page: geometry + line list.
 */
final class Page
{
    /** @var list<Line> */
    public array $lines = [];

    /** @var array<string,array{size:float,family:string}> */
    public array $fonts = [];

    public function __construct(
        public readonly int $number,
        public readonly float $width,
        public readonly float $height,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    public function textLength(): int
    {
        $total = 0;

        foreach ($this->lines as $line) {
            $total += $line->length();
        }

        return $total;
    }
}
