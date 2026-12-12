<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * HTML reader. DOM based (libxml is C, so this is still very fast), but the
 * tree is dropped as soon as the document has been emitted.
 */
final class HtmlReader implements ReaderInterface
{
    private const BLOCKS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'pre', 'blockquote', 'table', 'img'];

    public function name(): string
    {
        return 'html';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['html', 'htm', 'xhtml'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!class_exists(DOMDocument::class)) {
            throw new ConversionException('ext-dom is required to read HTML files.');
        }

        $html = @file_get_contents($path);

        if ($html === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        if (stripos($html, '<?xml') === false) {
            $html = '<meta charset="utf-8">' . $html;
        }

        $loaded = $dom->loadHTML($html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            throw new ConversionException('Invalid HTML document.');
        }

        $xpath = new DOMXPath($dom);
        $query = '//body//*[' . implode(' or ', array_map(static fn (string $tag): string => 'self::' . $tag, self::BLOCKS)) . ']';
        $nodes = $xpath->query($query);

        if ($nodes === false) {
            return;
        }

        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            if ($this->hasBlockAncestor($node)) {
                continue;
            }

            $this->emit($doc, $node, $xpath);
        }
    }

    private function hasBlockAncestor(DOMElement $element): bool
    {
        $parent = $element->parentNode;

        while ($parent instanceof DOMElement) {
            if (in_array(strtolower($parent->tagName), self::BLOCKS, true)) {
                return true;
            }

            $parent = $parent->parentNode;
        }

        return false;
    }

    private function emit(DoclingDocument $doc, DOMElement $element, DOMXPath $xpath): void
    {
        $tag = strtolower($element->tagName);

        if (preg_match('/^h([1-6])$/', $tag, $m) === 1) {
            $text = $this->text($element);

            if ($text !== '') {
                $doc->addText($text, TextItem::LABEL_TITLE, (int) $m[1]);
            }

            return;
        }

        if ($tag === 'table') {
            $rows = $this->table($element);

            if ($rows !== []) {
                $doc->addTable($rows);
            }

            return;
        }

        if ($tag === 'img') {
            $src = $element->getAttribute('src');

            if ($src !== '') {
                $alt = trim($element->getAttribute('alt'));
                $doc->addPicture($src, $alt === '' ? [] : [$alt]);
            }

            return;
        }

        $text = $this->text($element);

        if ($text === '') {
            return;
        }

        if ($tag === 'li') {
            $doc->addText($text, TextItem::LABEL_LIST);
        } elseif ($tag === 'pre') {
            $doc->addText(trim($element->textContent), TextItem::LABEL_CODE);
        } else {
            $doc->addText($text, TextItem::LABEL_PARAGRAPH);
        }
    }

    /**
     * @return list<list<array{t:string}>>
     */
    private function table(DOMElement $table): array
    {
        $rows = [];

        foreach ($table->getElementsByTagName('tr') as $tr) {
            $row = [];

            foreach ($tr->childNodes as $cell) {
                if (!$cell instanceof DOMElement) {
                    continue;
                }

                $tag = strtolower($cell->tagName);

                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }

                $row[] = [
                    't' => $this->text($cell),
                    'rs' => max(1, (int) ($cell->getAttribute('rowspan') ?: 1)),
                    'cs' => max(1, (int) ($cell->getAttribute('colspan') ?: 1)),
                ];
            }

            if ($row !== []) {
                $rows[] = $row;
            }
        }

        $width = 0;

        foreach ($rows as $row) {
            $width = max($width, count($row));
        }

        foreach ($rows as $index => $row) {
            $rows[$index] = array_pad($row, $width, ['t' => '']);
        }

        return $rows;
    }

    private function text(DOMNode $node): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $node->textContent ?? '');

        return trim($text);
    }
}
