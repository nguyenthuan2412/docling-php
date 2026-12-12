<?php

declare(strict_types=1);

namespace DoclingPhp\Layout;

/**
 * One extracted text line with geometry and font metrics.
 *
 * Deliberately a flat, tiny object - a 500 page PDF is ~10k of these, which
 * costs a couple of MB instead of tens of MB with a generic tree model.
 */
final class Line
{
    public function __construct(
        public string $text,
        public readonly float $left,
        public readonly float $top,
        public readonly float $width,
        public readonly float $height,
        public readonly float $size,
        public readonly string $font = '',
        public readonly bool $spaceBefore = false,
        public readonly bool $spaceAfter = false,
        public readonly bool $bold = false,
    ) {
    }

    public function right(): float
    {
        return $this->left + $this->width;
    }

    public function bottom(): float
    {
        return $this->top + $this->height;
    }

    public function centerY(): float
    {
        return $this->top + ($this->height / 2);
    }

    public function length(): int
    {
        return strlen($this->text);
    }
}
