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
use SimpleXMLElement;
use XMLReader;
use ZipArchive;

/**
 * XLSX reader: shared strings are streamed once, then each sheet is streamed
 * row by row and emitted as a table.
 */
final class XlsxReader implements ReaderInterface
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const MAX_ROWS = 50000;

    public function name(): string
    {
        return 'xlsx';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['xlsx'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ConversionException('ext-zip is required to read .xlsx files.');
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        Zip::assertSafe($real);

        $sharedStrings = $this->readSharedStrings($real);
        $sheets = $this->readSheetMap($real);

        if ($sheets === []) {
            throw new ConversionException('No worksheets found in xlsx.');
        }

        $sheetIndex = 0;

        foreach ($sheets as $sheetName => $target) {
            $sheetIndex++;
            $rows = $this->readSheet($real, $target, $sharedStrings);

            if ($rows === []) {
                continue;
            }

            // docling exports a worksheet as a table only (no sheet-name text
            // or caption), so match that to keep extracted content identical.
            $doc->addTable($rows, [], $sheetIndex);
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('XLSX produced no content.');
        }
    }

    /**
     * @return list<string>
     */
    private function readSharedStrings(string $real): array
    {
        $reader = new XMLReader();

        if (!@$reader->open('zip://' . $real . '#xl/sharedStrings.xml', null, LIBXML_NONET | LIBXML_COMPACT)) {
            return [];
        }

        $strings = [];
        $buffer = null;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $buffer = '';
                continue;
            }

            if (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA)
                && $buffer !== null
            ) {
                $buffer .= $reader->value;
                continue;
            }

            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si' && $buffer !== null) {
                $strings[] = $buffer;
                $buffer = null;
            }
        }

        $reader->close();

        return $strings;
    }

    /**
     * @return array<string,string> sheet name => zip target
     */
    private function readSheetMap(string $real): array
    {
        $workbookXml = $this->zipRead($real, 'xl/workbook.xml');
        $relsXml = $this->zipRead($real, 'xl/_rels/workbook.xml.rels');

        if ($workbookXml === null || $relsXml === null) {
            return [];
        }

        $targets = [];

        $rels = simplexml_load_string($relsXml);

        if ($rels instanceof SimpleXMLElement) {
            foreach ($rels->Relationship as $relationship) {
                $targets[(string) $relationship['Id']] = (string) $relationship['Target'];
            }
        }

        $workbook = simplexml_load_string($workbookXml);
        $sheets = [];

        if ($workbook instanceof SimpleXMLElement) {
            $workbook->registerXPathNamespace('m', self::NS_MAIN);
            $workbook->registerXPathNamespace('r', self::NS_REL);

            $nodes = $workbook->xpath('//m:sheets/m:sheet') ?: [];

            foreach ($nodes as $node) {
                $relId = (string) $node->attributes(self::NS_REL)['id'];
                $target = $targets[$relId] ?? '';

                if ($target === '') {
                    continue;
                }

                $target = ltrim($target, '/');

                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }

                $sheets[(string) $node['name']] = $target;
            }
        }

        return $sheets;
    }

    /**
     * @param list<string> $sharedStrings
     *
     * @return list<list<array{t:string}>>
     */
    private function readSheet(string $real, string $target, array $sharedStrings): array
    {
        $reader = new XMLReader();

        if (!@$reader->open('zip://' . $real . '#' . $target, null, LIBXML_NONET | LIBXML_COMPACT)) {
            return [];
        }

        $rows = [];
        /** @var array<int,string> $currentRow */
        $currentRow = [];
        $buffer = null;
        $cellType = '';
        $cellRef = '';
        $inCell = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->localName;

                if ($name === 'row') {
                    $currentRow = [];
                } elseif ($name === 'c') {
                    $inCell = true;
                    $cellType = (string) ($reader->getAttribute('t') ?? '');
                    $cellRef = (string) ($reader->getAttribute('r') ?? '');
                    $buffer = '';
                } elseif ($name === 'v' || $name === 't') {
                    $reader->read();

                    if ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                        $buffer = ($buffer ?? '') . $reader->value;
                    }
                }

                continue;
            }

            if ($reader->nodeType !== XMLReader::END_ELEMENT) {
                continue;
            }

            $name = $reader->localName;

            if ($name === 'c') {
                $value = $this->cellValue($buffer ?? '', $cellType, $sharedStrings);

                if ($value !== '') {
                    $column = $cellRef !== '' ? self::columnIndex($cellRef) : count($currentRow);
                    $currentRow[$column] = $value;
                }

                $inCell = false;
                $buffer = null;
            } elseif ($name === 'row') {
                if ($currentRow !== []) {
                    ksort($currentRow);
                    $rows[] = array_map(
                        static fn (string $cell): array => ['t' => $cell],
                        array_values($currentRow)
                    );
                }

                if (count($rows) >= self::MAX_ROWS) {
                    break;
                }
            }
        }

        $reader->close();

        return $this->normalize($rows);
    }

    /**
     * @param list<string> $sharedStrings
     */
    private function cellValue(string $raw, string $type, array $sharedStrings): string
    {
        if ($type === 's') {
            return $sharedStrings[(int) $raw] ?? '';
        }

        if ($type === 'b') {
            return $raw === '1' ? 'TRUE' : 'FALSE';
        }

        return trim($raw);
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

    private static function columnIndex(string $reference): int
    {
        $letters = preg_replace('/\d+/', '', $reference) ?? '';
        $index = 0;

        foreach (str_split(strtoupper($letters)) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return max(0, $index - 1);
    }

    private function zipRead(string $real, string $entry): ?string
    {
        $zip = new ZipArchive();

        if ($zip->open($real) !== true) {
            return null;
        }

        $content = $zip->getFromName($entry);
        $zip->close();

        return $content === false ? null : $content;
    }
}
