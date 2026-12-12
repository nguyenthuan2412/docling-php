<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\PictureItem;
use DoclingPhp\Document\TableItem;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;

/**
 * Imports an existing DoclingDocument JSON — either the native format or the
 * envelope returned by docling-serve (`{"document":{"json_content":{...}}}`).
 *
 * This makes the pipeline lossless in both directions: export with docling,
 * post-process with PHP, hand it back to docling.
 */
final class DoclingJsonReader implements ReaderInterface
{
    public function name(): string
    {
        return 'docling-json';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'json';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $payload = @file_get_contents($path);

        if ($payload === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            throw new ConversionException('Invalid JSON document.');
        }

        $data = $this->unwrap($decoded);

        if (!isset($data['texts']) && !isset($data['tables']) && !isset($data['pictures'])) {
            throw new ConversionException('JSON is not a DoclingDocument.');
        }

        $source = DoclingDocument::fromArray($data);

        foreach ($source->body() as [$collection, $index]) {
            if ($collection === 'texts') {
                $item = $source->texts()[$index];
                $doc->addText($item->text, $item->label, $item->level, $item->page);
            } elseif ($collection === 'tables') {
                $item = $source->tables()[$index];
                $doc->addTable($item->grid, $item->captions, $item->page);
            } else {
                $item = $source->pictures()[$index];
                $doc->addPicture($item->uri, $item->captions, $item->page, $item->classification);
            }
        }
    }

    /**
     * @param array<string,mixed> $decoded
     *
     * @return array<string,mixed>
     */
    private function unwrap(array $decoded): array
    {
        if (isset($decoded['document']['json_content']) && is_array($decoded['document']['json_content'])) {
            return $decoded['document']['json_content'];
        }

        if (isset($decoded['documents'][0]['json_content']) && is_array($decoded['documents'][0]['json_content'])) {
            return $decoded['documents'][0]['json_content'];
        }

        if (isset($decoded['json_content']) && is_array($decoded['json_content'])) {
            return $decoded['json_content'];
        }

        return $decoded;
    }
}
