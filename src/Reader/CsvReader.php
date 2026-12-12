<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;

/**
 * CSV / TSV reader - streams rows straight into a TableItem.
 */
final class CsvReader implements ReaderInterface
{
    private const MAX_ROWS = 100000;

    public function name(): string
    {
        return 'csv';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['csv', 'tsv'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $delimiter = Mime::extension($path) === 'tsv' ? "\t" : $this->detectDelimiter($handle);

        $rows = [];
        $width = 0;

        while (($record = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            if ($record === [null] || $record === []) {
                continue;
            }

            $row = [];

            foreach ($record as $value) {
                $row[] = ['t' => trim((string) $value)];
            }

            $width = max($width, count($row));
            $rows[] = $row;

            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
        }

        fclose($handle);

        if ($rows === []) {
            throw new ConversionException('CSV contained no rows.');
        }

        foreach ($rows as $index => $row) {
            $rows[$index] = array_pad($row, $width, ['t' => '']);
        }

        $doc->addTable($rows);
    }

    /**
     * @param resource $handle
     */
    private function detectDelimiter($handle): string
    {
        $sample = (string) fgets($handle, 4096);
        rewind($handle);

        $candidates = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];

        foreach ($candidates as $delimiter => $unused) {
            $candidates[$delimiter] = substr_count($sample, $delimiter);
        }

        arsort($candidates);

        return (string) array_key_first($candidates);
    }
}
