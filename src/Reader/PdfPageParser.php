<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Layout\Line;
use DoclingPhp\Layout\Page;
use Generator;
use XMLReader;

/**
 * Streams the XML produced by `pdftohtml -xml` and yields Page objects.
 *
 * Because it is a generator, only one page is alive at a time: peak memory is
 * O(largest page), not O(document).
 */
final class PdfPageParser
{
    /**
     * @return Generator<int,Page>
     */
    public function pages(string $xmlFile): Generator
    {
        $reader = new XMLReader();

        if (!@$reader->open($xmlFile, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ConversionException('Unable to open pdftohtml output.');
        }

        $page = null;
        /** @var array{text:string,left:float,top:float,width:float,height:float,font:string,bold:bool,plain:bool}|null $buffer */
        $buffer = null;
        $counter = 0;
        $bold = false;

        while ($reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::ELEMENT) {
                if ($reader->localName === 'b' || $reader->localName === 'strong') {
                    $bold = !$reader->isEmptyElement;
                    continue;
                }

                switch ($reader->localName) {
                    case 'page':
                        $counter++;
                        $number = (int) ($reader->getAttribute('number') ?? $counter);
                        $width = (float) ($reader->getAttribute('width') ?? 612.0);
                        $height = (float) ($reader->getAttribute('height') ?? 792.0);

                        $page = new Page($number > 0 ? $number : $counter, $width > 1 ? $width : 612.0, $height > 1 ? $height : 792.0);
                        break;

                    case 'fontspec':
                        if ($page !== null) {
                            $page->fonts[(string) $reader->getAttribute('id')] = [
                                'size' => (float) ($reader->getAttribute('size') ?? 0.0),
                                'family' => (string) ($reader->getAttribute('family') ?? ''),
                            ];
                        }
                        break;

                    case 'text':
                        if ($reader->isEmptyElement) {
                            break;
                        }

                        $buffer = [
                            'text' => '',
                            'left' => (float) ($reader->getAttribute('left') ?? 0.0),
                            'top' => (float) ($reader->getAttribute('top') ?? 0.0),
                            'width' => (float) ($reader->getAttribute('width') ?? 0.0),
                            'height' => (float) ($reader->getAttribute('height') ?? 0.0),
                            'font' => (string) ($reader->getAttribute('font') ?? ''),
                            'bold' => false,
                            'plain' => false,
                        ];
                        break;
                }

                continue;
            }

            if ($type === XMLReader::TEXT || $type === XMLReader::CDATA) {
                if ($buffer !== null) {
                    $buffer['text'] .= $reader->value;

                    if ($bold) {
                        $buffer['bold'] = true;
                    } else {
                        $buffer['plain'] = true;
                    }
                }

                continue;
            }

            if ($type !== XMLReader::END_ELEMENT) {
                continue;
            }

            if ($reader->localName === 'b' || $reader->localName === 'strong') {
                $bold = false;
                continue;
            }

            if ($reader->localName === 'text' && $buffer !== null) {
                $raw = $buffer['text'];
                $spaceBefore = preg_match('/^\s/u', $raw) === 1;
                $spaceAfter = preg_match('/\s$/u', $raw) === 1;
                $text = trim((string) preg_replace('/\s+/u', ' ', $raw));

                if ($text !== '' && $page !== null) {
                    $font = $page->fonts[$buffer['font']] ?? null;
                    $size = $font !== null && $font['size'] > 0 ? $font['size'] : $buffer['height'];

                    $page->lines[] = new Line(
                        $text,
                        $buffer['left'],
                        $buffer['top'],
                        $buffer['width'],
                        $buffer['height'],
                        $size > 0 ? $size : 10.0,
                        $font['family'] ?? '',
                        $spaceBefore,
                        $spaceAfter,
                        $buffer['bold'] && !$buffer['plain']
                    );
                }

                $buffer = null;
            } elseif ($reader->localName === 'page' && $page !== null) {
                yield $page;
                $page = null;
            }
        }

        $reader->close();

        if ($page !== null) {
            yield $page;
        }
    }
}
