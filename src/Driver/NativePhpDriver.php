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

            $this->emitProgress($options, ['stage' => 'reader', 'reader' => $reader->name()]);

            $started = microtime(true);
            $reader->read($source, $doc, $options);
            $elapsed = (microtime(true) - $started) * 1000.0;

            $this->emitProgress($options, ['stage' => 'reader_done', 'reader' => $reader->name()]);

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

    /**
     * @param array<string,mixed> $event
     */
    private function emitProgress(ConvertOptions $options, array $event): void
    {
        if (is_callable($options->progress)) {
            ($options->progress)($event);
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

        $current = $url;
        $body = '';
        $fetched = false;

        // Follow redirects manually so every hop is re-validated against SSRF.
        for ($hop = 0; $hop < 4; $hop++) {
            self::assertSafeUrl($current);
            $response = self::fetch($current);

            if ($response['status'] >= 300 && $response['status'] < 400 && $response['location'] !== null) {
                $current = self::resolveUrl($current, $response['location']);
                continue;
            }

            if ($response['status'] >= 400 || $response['body'] === '') {
                @unlink($target);

                throw new ConversionException(sprintf('Unable to download %s (HTTP %d).', $current, $response['status']));
            }

            $body = $response['body'];
            $fetched = true;
            break;
        }

        if (!$fetched) {
            @unlink($target);

            throw new ConversionException('Too many redirects while downloading ' . $url . '.');
        }

        if (file_put_contents($target, $body) === false) {
            throw new ConversionException(sprintf('Cannot write temporary file for %s.', $url));
        }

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
     * @return array{body:string,status:int,location:?string}
     */
    private static function fetch(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 60,
                'follow_location' => 0,
                'ignore_errors' => true,
                'method' => 'GET',
            ],
            'ssl' => ['verify_peer' => true],
        ]);

        $body = @file_get_contents($url, false, $context);
        $status = 0;
        $location = null;

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            } elseif (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }

        return ['body' => $body === false ? '' : $body, 'status' => $status, 'location' => $location];
    }

    private static function resolveUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);

        if (!is_array($parts)) {
            return $location;
        }

        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');

        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';

            return $scheme . '://' . $host . $port . $location;
        }

        $path = (string) ($parts['path'] ?? '/');
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $scheme . '://' . $host . $directory . $location;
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
