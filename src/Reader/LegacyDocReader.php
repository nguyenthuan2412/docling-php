<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Process;

/**
 * Legacy binary Word (.doc) reader via antiword or catdoc.
 *
 * If neither is installed the reader throws, which makes Converter escalate
 * to the docling-serve driver automatically (layout = auto).
 */
final class LegacyDocReader implements ReaderInterface
{
    public function name(): string
    {
        return 'doc';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['doc', 'dot'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        if (Process::available('antiword')) {
            $text = Process::run([Process::which('antiword'), '-w', '0', $real], null, $options->timeout);
        } elseif (Process::available('catdoc')) {
            $text = Process::run([Process::which('catdoc'), '-d', 'utf-8', $real], null, $options->timeout);
        } else {
            throw new ConversionException(
                'Legacy .doc requires "antiword" or "catdoc" ("brew install antiword"). '
                . 'Alternatively point Converter at a docling-serve instance.'
            );
        }

        foreach (preg_split('/\n\s*\n/u', trim($text)) ?: [] as $paragraph) {
            $paragraph = trim((string) preg_replace('/[ \t]+/u', ' ', $paragraph));

            if ($paragraph !== '') {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH);
            }
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('Legacy .doc produced no text.');
        }
    }
}
