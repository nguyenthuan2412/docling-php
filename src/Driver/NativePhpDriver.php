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
use DoclingPhp\Reader\EmlReader;
use DoclingPhp\Reader\EpubReader;
use DoclingPhp\Reader\HtmlReader;
use DoclingPhp\Reader\ImageReader;
use DoclingPhp\Reader\JatsXmlReader;
use DoclingPhp\Reader\LegacyDocReader;
use DoclingPhp\Reader\MarkdownReader;
use DoclingPhp\Reader\OdtReader;
use DoclingPhp\Reader\PdfReader;
use DoclingPhp\Reader\PptxReader;
use DoclingPhp\Reader\RtfReader;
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
            new OdtReader(),
            new PptxReader(),
            new XlsxReader(),
            new EpubReader(),
            new HtmlReader(),
            new MarkdownReader(),
            new AsciiDocReader(),
            new VttReader(),
            new JatsXmlReader(),
            new CsvReader(),
            new RtfReader(),
            new TxtReader(),
            new EmlReader(),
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

        if (!Mime::isUrl($source) && is_file($source)) {
            $limit = (int) (getenv('DOCLING_MAX_BYTES') ?: 268435456); // 256 MiB
            $size = @filesize($source);

            if ($size !== false && $size > $limit) {
                throw new ConversionException(sprintf(
                    'Refusing "%s": %d bytes exceeds the limit of %d (DOCLING_MAX_BYTES).',
                    basename($source),
                    $size,
                    $limit
                ));
            }
        }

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
        self::assertSafeUrl($url);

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

        $limit = (int) (getenv('DOCLING_MAX_BYTES') ?: 268435456);
        $size = @filesize($target);

        if ($size !== false && $size > $limit) {
            @unlink($target);

            throw new ConversionException(sprintf(
                'Refusing download: %d bytes exceeds the limit of %d (DOCLING_MAX_BYTES).',
                $size,
                $limit
            ));
        }

        return $target;
    }

    /**
     * Refuse non-http(s) and private/loopback targets to avoid SSRF when a
     * caller passes a user-supplied URL. Set DOCLING_ALLOW_PRIVATE=1 to opt out.
     */
    private static function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            throw new ConversionException('Only http(s) URLs are supported.');
        }

        if (getenv('DOCLING_ALLOW_PRIVATE')) {
            return;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            throw new ConversionException('URL has no host.');
        }

        $ips = [];

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $host;
        } else {
            $resolved = gethostbynamel($host);

            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }

        if ($ips === []) {
            throw new ConversionException(sprintf('Unable to resolve host "%s".', $host));
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new ConversionException(sprintf(
                    'Refusing to fetch private or loopback address "%s" (set DOCLING_ALLOW_PRIVATE=1 to override).',
                    $ip
                ));
            }
        }
    }
}
