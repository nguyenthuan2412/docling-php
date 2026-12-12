<?php

declare(strict_types=1);

namespace DoclingPhp\Driver;

use DoclingPhp\Contract\DriverInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Process;

/**
 * Reference driver: runs Python docling on the file and returns its exact
 * JSON + markdown.
 *
 * This is the only way to get byte-for-byte docling output (layout model,
 * TableFormer, image placeholders, glyph normalisation). Use it when parity
 * matters more than the "no Python" property:
 *
 *   Converter::make()->python()->convert('scan.pdf');
 *
 * Opt-in only; the native driver is used by default.
 */
final class PythonDoclingDriver implements DriverInterface
{
    private const MARKER = '__DOCLING_JSON__';

    public function __construct(
        private readonly string $python,
        private readonly int $timeout = 300,
    ) {
    }

    public static function defaultBinary(): string
    {
        $env = getenv('DOCLING_PYTHON');

        if (is_string($env) && $env !== '') {
            return $env;
        }

        $venv = dirname(__DIR__, 2) . '/.venv/bin/python';

        return is_file($venv) ? $venv : 'python3';
    }

    public function name(): string
    {
        return 'python-docling';
    }

    public function supports(string $source): bool
    {
        return is_file($source);
    }

    public function convert(string $source, ?ConvertOptions $options = null): DoclingDocument
    {
        $options ??= ConvertOptions::make();

        $output = Process::run(
            [$this->python, '-c', $this->script(), $source],
            null,
            max(1, $this->timeout)
        );

        $payload = null;

        foreach (explode("\n", $output) as $line) {
            $position = strpos($line, self::MARKER);

            if ($position === false) {
                continue;
            }

            $payload = substr($line, $position + strlen(self::MARKER));
        }

        if ($payload === null) {
            throw new ConversionException('python docling produced no JSON output.');
        }

        $decoded = json_decode($payload, true);

        if (!is_array($decoded) || !isset($decoded['document']) || !is_array($decoded['document'])) {
            throw new ConversionException('python docling returned invalid JSON.');
        }

        $document = DoclingDocument::fromArray($decoded['document']);

        return $document
            ->withRaw($decoded['document'], isset($decoded['markdown']) ? (string) $decoded['markdown'] : null)
            ->withMeta('converter', 'docling-php')
            ->withMeta('driver', $this->name())
            ->withMeta('engine', 'docling');
    }

    private function script(): string
    {
        return <<<'PY'
import json
import sys
from docling.document_converter import DocumentConverter

document = DocumentConverter().convert(sys.argv[1]).document
payload = {
    "document": document.export_to_dict(),
    "markdown": document.export_to_markdown(),
}
print("__DOCLING_JSON__" + json.dumps(payload, ensure_ascii=False))
PY;
    }
}
