<?php

declare(strict_types=1);

namespace DoclingPhp;

use DoclingPhp\Contract\DriverInterface;
use DoclingPhp\Driver\DoclingServeDriver;
use DoclingPhp\Driver\NativePhpDriver;
use DoclingPhp\Driver\PythonDoclingDriver;
use DoclingPhp\Exception\DoclingException;
use DoclingPhp\Exception\UnsupportedFormatException;

/**
 * Entry point.
 *
 *   use DoclingPhp\Converter;
 *
 *   $document = Converter::make()->convert('report.pdf');
 *   echo $document->markdown();
 *
 * Driver routing:
 *   layout = heuristic  -> native only (fastest, no models)
 *   layout = auto       -> native first, escalate to docling-serve if the
 *                          result is empty (e.g. scanned PDF without OCR)
 *   layout = ml         -> docling-serve first (full docling parity)
 */
final class Converter
{
    /** @var list<DriverInterface> */
    private array $drivers = [];

    private ConvertOptions $options;

    public function __construct(?ConvertOptions $options = null)
    {
        $this->options = $options ?? ConvertOptions::make();
    }

    /**
     * Wires the native driver and, if DOCLING_SERVE_URL is set, the ML driver.
     */
    public static function make(?ConvertOptions $options = null): self
    {
        $converter = new self($options);
        $converter->withDriver(new NativePhpDriver());

        $serve = DoclingServeDriver::fromEnv();

        if ($serve !== null) {
            $converter->withDriver($serve);
        }

        return $converter;
    }

    public function withDriver(DriverInterface $driver): self
    {
        $this->drivers[] = $driver;

        return $this;
    }

    public function serve(string $baseUrl, ?string $apiKey = null, int $timeout = 300): self
    {
        return $this->withDriver(new DoclingServeDriver(rtrim($baseUrl, '/'), $apiKey, $timeout));
    }

    /**
     * Use Python docling directly (opt-in) for byte-identical output.
     */
    public function python(?string $binary = null, int $timeout = 300): self
    {
        $driver = new PythonDoclingDriver($binary ?? PythonDoclingDriver::defaultBinary(), $timeout);
        array_unshift($this->drivers, $driver);

        return $this;
    }

    public function withOptions(ConvertOptions $options): self
    {
        $this->options = $options;

        return $this;
    }

    public function options(): ConvertOptions
    {
        return $this->options;
    }

    /**
     * @return list<DriverInterface>
     */
    public function drivers(): array
    {
        return $this->drivers;
    }

    public function convert(string $source, ?ConvertOptions $options = null): DoclingDocument
    {
        $options ??= $this->options;
        $failure = null;
        $fallback = null;

        foreach ($this->ordered($options) as $driver) {
            if (!$driver->supports($source)) {
                continue;
            }

            try {
                $this->emitProgress($options, ['stage' => 'driver', 'driver' => $driver->name()]);
                $document = $driver->convert($source, $options);
                $this->emitProgress($options, [
                    'stage' => 'done',
                    'driver' => $driver->name(),
                    'blocks' => count($document->body()),
                ]);

                if (!$document->isEmpty()) {
                    return $document;
                }

                $fallback ??= $document;
            } catch (DoclingException $exception) {
                $failure = $exception;
            }
        }

        if ($fallback !== null) {
            return $fallback;
        }

        throw $failure ?? UnsupportedFormatException::forSource($source);
    }

    public function markdown(string $source, ?ConvertOptions $options = null): string
    {
        return $this->convert($source, $options)->markdown();
    }

    public function plainText(string $source, ?ConvertOptions $options = null): string
    {
        return $this->convert($source, $options)->plainText();
    }

    /**
     * Convert and write to disk. Format: json | md | txt | html | doctags | latex
     */
    public function toFile(string $source, string $path, string $format = 'json', ?ConvertOptions $options = null): DoclingDocument
    {
        $document = $this->convert($source, $options);

        match (strtolower($format)) {
            'md', 'markdown' => $document->saveMarkdown($path),
            'txt', 'text' => file_put_contents($path, $document->plainText()),
            'html', 'htm' => $document->saveHtml($path),
            'doctags', 'dclt' => $document->saveDocTags($path),
            'latex', 'tex' => $document->saveLatex($path),
            default => $document->saveJson($path),
        };

        return $document;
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

    /**
     * @return list<DriverInterface>
     */
    private function ordered(ConvertOptions $options): array
    {
        $drivers = $this->drivers;

        if ($options->layout === ConvertOptions::LAYOUT_ML || $options->wantsMl()) {
            usort($drivers, static function (DriverInterface $a, DriverInterface $b): int {
                return (int) ($b instanceof DoclingServeDriver) <=> (int) ($a instanceof DoclingServeDriver);
            });
        }

        return $drivers;
    }
}
