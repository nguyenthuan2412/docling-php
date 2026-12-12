<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Zip;
use XMLReader;
use ZipArchive;

/**
 * PPTX reader: one XMLReader pass per slide, preserving slide order, tables
 * and shape order. Memory is bounded by the largest single slide.
 */
final class PptxReader implements ReaderInterface
{
    public function name(): string
    {
        return 'pptx';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'pptx';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ConversionException('ext-zip is required to read .pptx files.');
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        Zip::assertSafe($real);

        $zip = new ZipArchive();

        if ($zip->open($real) !== true) {
            throw new ConversionException('Unable to open pptx container.');
        }

        $slides = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m) === 1) {
                $slides[(int) $m[1]] = $name;
            }
        }

        $zip->close();

        if ($slides === []) {
            throw new ConversionException('No slides found in pptx.');
        }

        ksort($slides);
        $page = 0;

        foreach ($slides as $number => $entry) {
            $page++;
            $items = $this->readSlide($real, $entry);

            if ($items === []) {
                continue;
            }

            $first = true;

            foreach ($items as $item) {
                if ($item['kind'] === 'table') {
                    $doc->addTable($item['grid'], [], $page);
                    $first = false;
                    continue;
                }

                $label = TextItem::LABEL_PARAGRAPH;

                if ($first) {
                    $label = $item['title'] ? TextItem::LABEL_TITLE : TextItem::LABEL_SECTION;
                }

                $first = false;
                $doc->addText($item['text'], $label, 2, $page);
            }
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('PPTX produced no content.');
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function readSlide(string $real, string $entry): array
    {
        $reader = new XMLReader();

        if (!@$reader->open('zip://' . $real . '#' . $entry, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return [];
        }

        $items = [];
        $buffer = null;
        $isTitle = false;
        $cell = null;
        $row = [];
        $rows = [];
        $inTable = 0;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->localName;

                switch ($name) {
                    case 'ph':
                        if ($buffer === null) {
                            $type = $reader->getAttribute('type');

                            if ($type === 'title' || $type === 'ctrTitle') {
                                $isTitle = true;
                            }
                        }
                        break;

                    case 'tbl':
                        if (!$reader->isEmptyElement) {
                            $inTable++;
                        }
                        break;

                    case 'tr':
                        $row = [];
                        break;

                    case 'tc':
                        if (!$reader->isEmptyElement) {
                            $cell = '';
                        }
                        break;

                    case 'p':
                        if (!$reader->isEmptyElement) {
                            $buffer = '';
                        }
                        break;
                }

                continue;
            }

            if (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) && $buffer !== null) {
                $buffer .= $reader->value;
                continue;
            }

            if ($reader->nodeType !== XMLReader::END_ELEMENT) {
                continue;
            }

            switch ($reader->localName) {
                case 'p':
                    if ($buffer === null) {
                        break;
                    }

                    $text = trim((string) preg_replace('/\s+/u', ' ', $buffer));
                    $buffer = null;

                    if ($cell !== null) {
                        $cell .= ($cell === '' ? '' : ' ') . $text;
                    } elseif ($text !== '') {
                        $items[] = ['kind' => 'text', 'text' => $text, 'title' => $isTitle];
                        $isTitle = false;
                    }
                    break;

                case 'tc':
                    if ($cell !== null) {
                        $row[] = ['t' => trim($cell)];
                        $cell = null;
                    }
                    break;

                case 'tr':
                    if ($row !== []) {
                        $rows[] = $row;
                        $row = [];
                    }
                    break;

                case 'tbl':
                    $inTable = max(0, $inTable - 1);

                    if ($inTable === 0 && $rows !== []) {
                        $width = 0;

                        foreach ($rows as $tableRow) {
                            $width = max($width, count($tableRow));
                        }

                        foreach ($rows as $index => $tableRow) {
                            $rows[$index] = array_pad($tableRow, $width, ['t' => '']);
                        }

                        $items[] = ['kind' => 'table', 'grid' => $rows];
                        $rows = [];
                    }
                    break;
            }
        }

        $reader->close();

        return $items;
    }
}
