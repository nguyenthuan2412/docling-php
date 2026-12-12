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

/**
 * DOCX reader built on XMLReader (SAX-style).
 *
 * A 50 MB docx that would cost ~500 MB with simplexml_load_file() stays in
 * single-digit MB here: only the current paragraph/row buffer is alive.
 */
final class DocxReader implements ReaderInterface
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function name(): string
    {
        return 'docx';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['docx', 'dotx'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        Zip::assertSafe($real);

        $reader = new XMLReader();
        $uri = 'zip://' . $real . '#word/document.xml';

        if (!@$reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ConversionException(
                'Unable to read word/document.xml. Install ext-zip (or check this is a valid .docx).'
            );
        }

        /** @var array{text:string,style:string,list:bool}|null $para */
        $para = null;
        $cell = null;
        /** @var list<array{t:string}> $row */
        $row = [];
        /** @var list<list<array{t:string}>> $rows */
        $rows = [];
        $tableDepth = 0;
        $paragraphs = 0;

        while ($reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::ELEMENT) {
                $name = $reader->localName;
                $empty = $reader->isEmptyElement;

                switch ($name) {
                    case 'tbl':
                        if ($empty) {
                            break;
                        }

                        $tableDepth++;

                        if ($tableDepth === 1) {
                            $rows = [];
                        }
                        break;

                    case 'tr':
                        if ($empty || $tableDepth !== 1) {
                            break;
                        }

                        $row = [];
                        break;

                    case 'tc':
                        if ($empty || $tableDepth > 1) {
                            break;
                        }

                        $cell = '';
                        break;

                    case 'p':
                        if ($empty) {
                            break;
                        }

                        $para = ['text' => '', 'style' => '', 'list' => false];
                        break;

                    case 'pStyle':
                        // <w:pStyle w:val="Heading1"/> is self-closing, so the
                        // attribute must be read regardless of $empty.
                        if ($para !== null) {
                            $value = $reader->getAttributeNs('val', self::NS_W)
                                ?? $reader->getAttribute('val')
                                ?? $reader->getAttribute('w:val');

                            if ($value !== null && $value !== '') {
                                $para['style'] = (string) $value;
                            }
                        }
                        break;

                    case 'numPr':
                        if ($para !== null) {
                            $para['list'] = true;
                        }
                        break;

                    case 'tab':
                        if ($para !== null) {
                            $para['text'] .= "\t";
                        }
                        break;

                    case 'br':
                        if ($para !== null) {
                            $para['text'] .= "\n";
                        }
                        break;
                }

                continue;
            }

            if ($type === XMLReader::TEXT || $type === XMLReader::CDATA) {
                if ($para !== null) {
                    $para['text'] .= $reader->value;
                }

                continue;
            }

            if ($type !== XMLReader::END_ELEMENT) {
                continue;
            }

            switch ($reader->localName) {
                case 'p':
                    if ($para === null) {
                        break;
                    }

                    $text = trim($para['text']);

                    if ($cell !== null) {
                        if ($text !== '') {
                            $cell .= ($cell === '' ? '' : "\n") . $text;
                        }
                    } elseif ($tableDepth === 0 && $text !== '') {
                        $this->emitParagraph($doc, $text, $para['style'], $para['list']);
                        $paragraphs++;
                    }

                    $para = null;
                    break;

                case 'tc':
                    if ($tableDepth !== 1 || $cell === null) {
                        break;
                    }

                    $row[] = ['t' => trim($cell)];
                    $cell = null;
                    break;

                case 'tr':
                    if ($tableDepth !== 1 || $row === []) {
                        break;
                    }

                    $rows[] = $row;
                    $row = [];
                    break;

                case 'tbl':
                    $tableDepth--;

                    if ($tableDepth === 0 && $rows !== []) {
                        $doc->addTable($this->normalize($rows));
                        $rows = [];
                    }
                    break;
            }
        }

        $reader->close();

        if ($paragraphs === 0 && $doc->tables() === []) {
            throw new ConversionException('DOCX produced no content (empty document?).');
        }
    }

    /**
     * @param list<list<array{t:string}>> $rows
     *
     * @return list<list<array{t:string}>>
     */
    private function normalize(array $rows): array
    {
        $width = 0;

        foreach ($rows as $row) {
            $width = max($width, count($row));
        }

        foreach ($rows as $index => $row) {
            $rows[$index] = array_pad($row, $width, ['t' => '']);
        }

        return $rows;
    }

    private function emitParagraph(DoclingDocument $doc, string $text, string $style, bool $list): void
    {
        if ($list) {
            $doc->addText($text, TextItem::LABEL_LIST);
            return;
        }

        $style = strtolower($style);

        if ($style === 'title') {
            $doc->addText($text, TextItem::LABEL_TITLE, 1);
            return;
        }

        if ($style === 'subtitle') {
            $doc->addText($text, TextItem::LABEL_TITLE, 2);
            return;
        }

        if (preg_match('/^heading\s*([1-9])$/', $style, $m) === 1) {
            $doc->addText($text, TextItem::LABEL_SECTION, (int) $m[1]);
            return;
        }

        $doc->addText($text, TextItem::LABEL_PARAGRAPH);
    }
}
