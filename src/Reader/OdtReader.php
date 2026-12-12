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
 * OpenDocument Text (.odt) reader.
 *
 * Streams content.xml with XMLReader (no DOM for the body) so large documents
 * stay cheap. Headings, paragraphs, lists and tables are mapped to the same
 * DoclingDocument structure the other readers emit.
 */
final class OdtReader implements ReaderInterface
{
    private const NS_TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';

    public function name(): string
    {
        return 'odt';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'odt';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ConversionException('ext-zip is required to read .odt files.');
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        Zip::assertSafe($real);

        $reader = new XMLReader();

        if (!@$reader->open('zip://' . $real . '#content.xml', null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ConversionException('Unable to read content.xml (is this a valid .odt?).');
        }

        $buffer = '';
        $headingLevel = null;
        $inCell = false;
        $cellText = '';
        $inTable = false;
        /** @var list<array{t:string}> $row */
        $row = [];
        /** @var list<list<array{t:string}>> $rows */
        $rows = [];

        while ($reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'h':
                        $buffer = '';
                        $headingLevel = (int) ($reader->getAttributeNs('outline-level', self::NS_TEXT) ?? 1);
                        break;

                    case 'p':
                        $buffer = '';
                        break;

                    case 's':
                        $buffer .= ' ';
                        break;

                    case 'tab':
                        $buffer .= "\t";
                        break;

                    case 'line-break':
                        $buffer .= "\n";
                        break;

                    case 'table':
                        $inTable = true;
                        $rows = [];
                        break;

                    case 'table-row':
                        $row = [];
                        break;

                    case 'table-cell':
                        $inCell = true;
                        $cellText = '';
                        break;
                }

                continue;
            }

            if ($type === XMLReader::TEXT || $type === XMLReader::CDATA) {
                if ($inCell) {
                    $cellText .= $reader->value;
                } else {
                    $buffer .= $reader->value;
                }

                continue;
            }

            if ($type !== XMLReader::END_ELEMENT) {
                continue;
            }

            switch ($reader->localName) {
                case 'h':
                    $text = $this->squash($buffer);

                    if ($text !== '') {
                        $level = max(1, min(6, $headingLevel ?? 1));
                        $doc->addText($text, $level <= 1 ? TextItem::LABEL_TITLE : TextItem::LABEL_SECTION, $level);
                    }

                    $buffer = '';
                    $headingLevel = null;
                    break;

                case 'p':
                    if ($inCell) {
                        $cellText = $this->squash($cellText) . ' ';
                        $buffer = '';
                        break;
                    }

                    $text = $this->squash($buffer);

                    if ($text !== '') {
                        $doc->addText($text, TextItem::LABEL_PARAGRAPH, 0);
                    }

                    $buffer = '';
                    break;

                case 'table-cell':
                    $inCell = false;
                    $row[] = ['t' => $this->squash($cellText)];
                    $cellText = '';
                    break;

                case 'table-row':
                    if ($row !== []) {
                        $rows[] = $row;
                    }

                    $row = [];
                    break;

                case 'table':
                    $inTable = false;

                    if ($rows !== []) {
                        $doc->addTable($rows);
                    }

                    $rows = [];
                    break;
            }
        }

        $reader->close();
    }

    private function squash(string $text): string
    {
        return (string) preg_replace('/[ \t]+/u', ' ', trim($text));
    }
}
