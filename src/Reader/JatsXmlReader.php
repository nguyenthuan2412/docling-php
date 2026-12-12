<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use XMLReader;

/**
 * JATS / PubMed XML reader (streaming).
 *
 * Maps the JATS article structure onto the docling document model:
 *   article-title      -> title (level 1)
 *   sec > title        -> section_header (level = sec nesting depth)
 *   p                  -> paragraph
 *   abstract > title   -> section_header (level 1)
 *   table-wrap > table -> table
 *   fig > caption      -> caption
 */
final class JatsXmlReader implements ReaderInterface
{
    public function name(): string
    {
        return 'jats';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['xml', 'nxml', 'jats'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        $reader = new XMLReader();

        if (!@$reader->open($real, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ConversionException('Unable to parse XML.');
        }

        /** @var list<string> $stack */
        $stack = [];
        $buffer = null;
        $bufferKind = null;
        $bufferLevel = 0;

        $rows = [];
        $row = [];
        $cell = null;
        $inTable = false;
        $produced = 0;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = strtolower($reader->localName);
                $empty = $reader->isEmptyElement;

                if (!$empty) {
                    $stack[] = $name;
                }

                switch ($name) {
                    case 'article-title':
                        $buffer = '';
                        $bufferKind = 'title';
                        $bufferLevel = 1;
                        break;

                    case 'title':
                        $buffer = '';
                        $bufferKind = 'heading';
                        $bufferLevel = $this->sectionDepth($stack) + 1;
                        break;

                    case 'p':
                        if ($cell === null) {
                            $buffer = '';
                            $bufferKind = 'paragraph';
                            $bufferLevel = 0;
                        }
                        break;

                    case 'caption':
                        if ($cell === null) {
                            $buffer = '';
                            $bufferKind = 'caption';
                            $bufferLevel = 0;
                        }
                        break;

                    case 'table':
                        $inTable = true;
                        $rows = [];
                        break;

                    case 'tr':
                        $row = [];
                        break;

                    case 'td':
                    case 'th':
                        $cell = '';
                        break;
                }

                continue;
            }

            if ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                $value = (string) preg_replace('/\s+/u', ' ', $reader->value);

                if ($cell !== null) {
                    $cell .= $value;
                } elseif ($buffer !== null) {
                    $buffer .= $value;
                }

                continue;
            }

            if ($reader->nodeType !== XMLReader::END_ELEMENT) {
                continue;
            }

            array_pop($stack);
            $name = strtolower($reader->localName);

            switch ($name) {
                case 'article-title':
                case 'title':
                case 'p':
                case 'caption':
                    if ($buffer !== null && $cell === null) {
                        $text = trim($buffer);
                        $buffer = null;

                        if ($text !== '') {
                            match ($bufferKind) {
                                'title' => $doc->addText($text, TextItem::LABEL_TITLE, 1),
                                'heading' => $bufferLevel <= 1
                                    ? $doc->addText($text, TextItem::LABEL_TITLE, 1)
                                    : $doc->addText($text, TextItem::LABEL_SECTION, min(6, $bufferLevel)),
                                'caption' => $doc->addText($text, TextItem::LABEL_CAPTION),
                                default => $doc->addText($text, TextItem::LABEL_PARAGRAPH),
                            };

                            $produced++;
                        }
                    }
                    break;

                case 'td':
                case 'th':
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

                case 'table':
                    if ($rows !== []) {
                        $width = 0;

                        foreach ($rows as $tableRow) {
                            $width = max($width, count($tableRow));
                        }

                        foreach ($rows as $index => $tableRow) {
                            $rows[$index] = array_pad($tableRow, $width, ['t' => '']);
                        }

                        $doc->addTable($rows);
                        $produced++;
                    }

                    $inTable = false;
                    $rows = [];
                    break;
            }
        }

        $reader->close();

        if ($produced === 0) {
            throw new ConversionException('XML file contained no JATS-style content.');
        }
    }

    /**
     * @param list<string> $stack
     */
    private function sectionDepth(array $stack): int
    {
        $depth = 0;

        foreach ($stack as $name) {
            if ($name === 'sec') {
                $depth++;
            }
        }

        return $depth;
    }
}
