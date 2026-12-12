<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * Format detection without any extension or external binary.
 */
final class Mime
{
    private const MAP = [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        'dotx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ppt' => 'application/vnd.ms-powerpoint',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'html' => 'text/html',
        'htm' => 'text/html',
        'xhtml' => 'application/xhtml+xml',
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'csv' => 'text/csv',
        'tsv' => 'text/tab-separated-values',
        'txt' => 'text/plain',
        'rtf' => 'application/rtf',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'epub' => 'application/epub+zip',
        'eml' => 'message/rfc822',
        'json' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'bmp' => 'image/bmp',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'adoc' => 'text/asciidoc',
        'asciidoc' => 'text/asciidoc',
        'asc' => 'text/asciidoc',
        'vtt' => 'text/vtt',
        'xml' => 'application/xml',
        'jats' => 'application/xml',
        'nxml' => 'application/xml',
        'wav' => 'audio/wav',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'flac' => 'audio/flac',
        'ogg' => 'audio/ogg',
    ];

    public static function extension(string $path): string
    {
        return strtolower((string) pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));
    }

    public static function fromPath(string $path): string
    {
        $extension = self::extension($path);

        return self::MAP[$extension] ?? 'application/octet-stream';
    }

    public static function isKnown(string $path): bool
    {
        return isset(self::MAP[self::extension($path)]);
    }

    public static function isUrl(string $source): bool
    {
        return (bool) preg_match('#^https?://#i', $source);
    }

    /**
     * OOXML files are zip containers; verify by magic bytes rather than
     * trusting the extension.
     */
    public static function isZip(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $magic = (string) fread($handle, 4);
        fclose($handle);

        return $magic === "PK\x03\x04";
    }

    public static function isPdf(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $magic = (string) fread($handle, 5);
        fclose($handle);

        return $magic === '%PDF-';
    }

    public static function isImage(string $path): bool
    {
        return in_array(self::extension($path), ['png', 'jpg', 'jpeg', 'tif', 'tiff', 'bmp', 'webp', 'gif'], true);
    }
}
