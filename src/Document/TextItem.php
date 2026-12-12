<?php

declare(strict_types=1);

namespace DoclingPhp\Document;

/**
 * A text-bearing element of the document body (title, paragraph, list item, ...).
 *
 * Kept intentionally tiny: one instance per block, strings only.
 * On a 100k-word PDF this stays in the low single-digit MB range.
 */
final class TextItem
{
    public const LABEL_TITLE = 'title';
    public const LABEL_SECTION = 'section_header';
    public const LABEL_PARAGRAPH = 'paragraph';
    public const LABEL_LIST = 'list_item';
    public const LABEL_CAPTION = 'caption';
    public const LABEL_FOOTNOTE = 'footnote';
    public const LABEL_CODE = 'code';
    public const LABEL_FORMULA = 'formula';
    public const LABEL_REFERENCE = 'reference';

    /**
     * @param array<string,mixed> $prov       provenance (page + bounding box)
     * @param float|null          $confidence OCR mean confidence in [0,100], when known
     */
    public function __construct(
        public readonly string $selfRef,
        public readonly string $text,
        public readonly string $label = self::LABEL_PARAGRAPH,
        public readonly int $level = 0,
        public readonly ?int $page = null,
        public readonly array $prov = [],
        public readonly ?float $confidence = null,
    ) {
    }

    public function isHeading(): bool
    {
        return $this->label === self::LABEL_TITLE || $this->label === self::LABEL_SECTION;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $out = [
            'self_ref' => $this->selfRef,
            'label' => $this->label,
            'text' => $this->text,
            'level' => $this->level,
        ];

        if ($this->prov !== []) {
            $out['prov'] = $this->prov;
        } elseif ($this->page !== null) {
            $out['prov'] = [['page_no' => $this->page]];
        }

        if ($this->confidence !== null) {
            $out['confidence'] = round($this->confidence, 2);
        }

        return $out;
    }
}
