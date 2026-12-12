<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Document\TextItem;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;

/**
 * Basic .eml (RFC 822 / MIME) reader.
 *
 * Extracts the Subject as a title and the best text body: text/html parts are
 * converted through the HTML reader (preferred), otherwise text/plain parts are
 * split into paragraphs. Handles multipart (recursively), base64 and
 * quoted-printable transfer encodings, and non-UTF-8 charsets.
 */
final class EmlReader implements ReaderInterface
{
    private const MAX_DEPTH = 6;

    public function name(): string
    {
        return 'eml';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'eml';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        $raw = (string) file_get_contents($real);
        [$headers] = $this->splitHeaders($raw);
        $subject = $this->decodeHeader($headers['subject'] ?? '');

        if ($subject !== '') {
            $doc->addText($subject, TextItem::LABEL_TITLE, 1);
        }

        $parts = $this->parseMessage($raw, 0);
        $html = [];
        $plain = [];

        foreach ($parts as $part) {
            if ($part['type'] === 'text/html') {
                $html[] = $part['body'];
            } elseif ($part['type'] === 'text/plain') {
                $plain[] = $part['body'];
            }
        }

        $produced = false;
        $reader = new HtmlReader();

        foreach ($html !== [] ? $html : [] as $body) {
            $produced = $this->readHtml($body, $reader, $doc, $options) || $produced;
        }

        if ($html === []) {
            foreach ($plain as $body) {
                $paragraphs = preg_split('/\n\s*\n/u', trim($body)) ?: [];

                foreach ($paragraphs as $paragraph) {
                    $paragraph = trim($paragraph);

                    if ($paragraph !== '') {
                        $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0);
                        $produced = true;
                    }
                }
            }
        }

        if (!$produced && $doc->isEmpty()) {
            throw new ConversionException('Email contained no readable text part.');
        }
    }

    private function readHtml(string $body, HtmlReader $reader, DoclingDocument $doc, ConvertOptions $options): bool
    {
        $base = tempnam(sys_get_temp_dir(), 'docling-eml-');

        if ($base === false) {
            return false;
        }

        $file = $base . '.html';
        @rename($base, $file);
        file_put_contents($file, $body);

        try {
            $before = count($doc->texts());
            $reader->read($file, $doc, $options);

            return count($doc->texts()) > $before;
        } catch (\Throwable) {
            return false;
        } finally {
            @unlink($file);
        }
    }

    /**
     * @return list<array{type:string,body:string}>
     */
    private function parseMessage(string $raw, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        [$headers, $body] = $this->splitHeaders($raw);
        $type = strtolower($headers['content-type'] ?? 'text/plain');
        $encoding = strtolower($headers['content-transfer-encoding'] ?? '');

        if (str_starts_with($type, 'multipart/')) {
            if (preg_match('/boundary="?([^";]+)"?/i', $type, $match) !== 1) {
                return [];
            }

            $parts = [];
            $sections = preg_split(
                '/--' . preg_quote($match[1], '/') . '(?:--)?\r?\n/',
                $body
            ) ?: [];

            foreach ($sections as $section) {
                $section = trim($section, "\r\n");

                if ($section === '') {
                    continue;
                }

                foreach ($this->parseMessage($section, $depth + 1) as $part) {
                    $parts[] = $part;
                }
            }

            return $parts;
        }

        $text = $this->decodeBody($body, $encoding);

        if (preg_match('/charset="?([^";]+)"?/i', $type, $charset) === 1) {
            $charset = trim($charset[1]);

            if (strcasecmp($charset, 'UTF-8') !== 0 && $charset !== '') {
                $converted = @mb_convert_encoding($text, 'UTF-8', $charset);

                if (is_string($converted)) {
                    $text = $converted;
                }
            }
        }

        return [['type' => str_starts_with($type, 'text/html') ? 'text/html' : 'text/plain', 'body' => $text]];
    }

    private function decodeBody(string $body, string $encoding): string
    {
        if ($encoding === 'base64') {
            $decoded = base64_decode(preg_replace('/\s+/', '', $body) ?? '', true);

            return $decoded !== false ? $decoded : $body;
        }

        if ($encoding === 'quoted-printable') {
            return quoted_printable_decode($body);
        }

        return $body;
    }

    private function decodeHeader(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

            if (is_string($decoded) && $decoded !== '') {
                return trim($decoded);
            }
        }

        return trim($value);
    }

    /**
     * @return array{0:array<string,string>,1:string} [headers, body]
     */
    private function splitHeaders(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $position = strpos($raw, "\n\n");
        $headerBlock = $position === false ? $raw : substr($raw, 0, $position);
        $body = $position === false ? '' : substr($raw, $position + 2);
        $headers = [];
        $last = null;

        foreach (explode("\n", $headerBlock) as $line) {
            if ($line === '') {
                continue;
            }

            if ($line[0] === ' ' || $line[0] === "\t") {
                if ($last !== null) {
                    $headers[$last] .= ' ' . trim($line);
                }

                continue;
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $key = strtolower(trim(substr($line, 0, $colon)));
            $headers[$key] = trim(substr($line, $colon + 1));
            $last = $key;
        }

        return [$headers, $body];
    }
}
