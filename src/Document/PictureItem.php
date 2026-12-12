<?php

declare(strict_types=1);

namespace DoclingPhp\Document;

/**
 * An image/figure reference inside the document.
 */
final class PictureItem
{
    /**
     * @param list<string> $captions
     */
    public function __construct(
        public readonly string $selfRef,
        public readonly string $uri,
        public readonly array $captions = [],
        public readonly ?int $page = null,
        public readonly ?string $classification = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $out = [
            'self_ref' => $this->selfRef,
            'label' => 'picture',
            'image' => ['uri' => $this->uri],
            'captions' => array_map(
                static fn (string $caption): array => ['text' => $caption],
                $this->captions
            ),
        ];

        if ($this->classification !== null) {
            $out['classification'] = $this->classification;
        }

        if ($this->page !== null) {
            $out['prov'] = [['page_no' => $this->page]];
        }

        return $out;
    }
}
