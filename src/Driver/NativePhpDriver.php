<?php

declare(strict_types=1);

namespace DoclingPhp\Driver;

use DoclingPhp\Contract\DriverInterface;
use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Exception\UnsupportedFormatException;
use DoclingPhp\Reader\AsciiDocReader;
use DoclingPhp\Reader\AudioReader;
use DoclingPhp\Reader\CsvReader;
use DoclingPhp\Reader\DoclingJsonReader;
use DoclingPhp\Reader\DocxReader;
use DoclingPhp\Reader\HtmlReader;
use DoclingPhp\Reader\ImageReader;
use DoclingPhp\Reader\JatsXmlReader;
use DoclingPhp\Reader\LegacyDocReader;
use DoclingPhp\Reader\MarkdownReader;
use DoclingPhp\Reader\PdfReader;
use DoclingPhp\Reader\PptxReader;
use DoclingPhp\Reader\TxtReader;
use DoclingPhp\Reader\VttReader;
use DoclingPhp\Reader\XlsxReader;
use DoclingPhp\Support\Mime;

/**
 * The default driver: no Python, no ML runtime, no network.
 */
final class NativePhpDriver implements DriverInterface
{
    /** @var list<ReaderInterface> */
    private array $readers;

    /**
     * @param list<ReaderInterface>|null $readers
     */
    public function __construct(?array $readers = null)
    {
        $this->readers = $readers ?? [
            new DoclingJsonReader(),
            new PdfReader(),
            new DocxReader(),
            new LegacyDocReader(),
            new PptxReader(),
            new XlsxReader(),
            new HtmlReader(),
            new MarkdownReader(),
            new AsciiDocReader(),
            new VttReader(),
            new JatsXmlReader(),
            new CsvReader(),
            new TxtReader(),
            new ImageReader(),
            new AudioReader(),
        ];
    }

    public function name(): string
    {
        return 'native';
    }

    public function supports(string $source): bool
    {
        if (Mime::isUrl($source)) {
            return Mime::isKnown($source);
        }

        return is_file($source) && $this->readerFor($source) !== null;
    }

    public function convert(string $source, ?ConvertOptions $options = null): DoclingDocument
    {
        $options ??= ConvertOptions::make();
        $temporary = null;

        if (Mime::isUrl($source)) {
            $temporary = $this->download($source);
            $source = $temporary;
        }

        try {
            $reader = $this->readerFor($source);

            if ($reader === null) {
                throw UnsupportedFormatException::forSource($source);
            }

            $doc = new DoclingDocument(
                basename($source),
                Mime::isPdf($source) ? 'application/pdf' : Mime::fromPath($source)
            );

            $started = microtime(true);
            $reader->read($source, $doc, $options);
            $elapsed = (microtime(true) - $started) * 1000.0;

            return $doc
                ->withMeta('converter', 'docling-php')
                ->withMeta('driver', $this->name())
                ->withMeta('reader', $reader->name())
                ->withMeta('duration_ms', round($elapsed, 3));
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function readerFor(string $path): ?ReaderInterface
    {
        foreach ($this->readers as $reader) {
            if ($reader->supports($path)) {
                return $reader;
            }
        }

        return null;
    }

    private function download(string $url): string
    {
        $extension = Mime::extension($url);
        $temp = tempnam(sys_get_temp_dir(), 'docling-dl-');

        if ($temp === false) {
            throw new ConversionException('Cannot allocate temporary file.');
        }

        $target = $temp . ($extension !== '' ? '.' . $extension : '');
        @rename($temp, $target);

        $handle = fopen($target, 'wb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Cannot write temporary file for %s.', $url));
        }

        $context = stream_context_create([
            'http' => ['timeout' => 60, 'follow_location' => 1],
            'ssl' => ['verify_peer' => true],
        ]);

        $input = @fopen($url, 'rb', false, $context);
        fclose($handle);

        if ($input === false) {
            @unlink($target);

            throw new ConversionException(sprintf('Unable to download %s.', $url));
        }

        $out = fopen($target, 'wb');
        stream_copy_to_stream($input, $out);
        fclose($input);
        fclose($out);

        return $target;
    }
}
