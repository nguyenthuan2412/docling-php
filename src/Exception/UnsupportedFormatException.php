<?php

declare(strict_types=1);

namespace DoclingPhp\Exception;

/**
 * Thrown when no reader/driver can handle the given input.
 */
final class UnsupportedFormatException extends DoclingException
{
    public static function forSource(string $source): self
    {
        return new self(sprintf(
            'No reader available for "%s". Supported: pdf, docx, doc, pptx, xlsx, html, md, adoc, csv, tsv, vtt, '
            . 'xml/jats, json (DoclingDocument), png, jpg, tiff, bmp, webp, gif, wav, mp3, m4a, flac, ogg.',
            $source
        ));
    }
}
