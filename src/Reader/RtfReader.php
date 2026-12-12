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
 * Basic RTF reader.
 *
 * RTF is a control-word format, not a document tree. This extracts readable
 * text: destination groups (font/colour tables, pictures, headers) are dropped,
 * \par / \line / \tab are honoured, \uN and \'hh escapes are decoded (Windows-1252),
 * then paragraphs are split on blank lines. It is deliberately dependency-free;
 * complex RTF may need a dedicated parser.
 */
final class RtfReader implements ReaderInterface
{
    public function name(): string
    {
        return 'rtf';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'rtf';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        $text = $this->toText((string) file_get_contents($real));
        $paragraphs = preg_split('/\n\s*\n/u', trim($text)) ?: [];
        $produced = 0;

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim((string) preg_replace('/[ \t]+/u', ' ', $paragraph));

            if ($paragraph !== '') {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH, 0);
                $produced++;
            }
        }

        if ($produced === 0) {
            throw new ConversionException('RTF produced no extractable text.');
        }
    }

    private function toText(string $rtf): string
    {
        // Drop non-nested destination groups (\*, fonttbl, pict, ...).
        $rtf = (string) preg_replace('/\{\\\\\*[^{}]*\}/s', '', $rtf);
        $rtf = (string) preg_replace(
            '/\{\\\\(?:fonttbl|colortbl|stylesheet|info|pict|object|header|footer|footnote|field|listtable|listoverridetable|generator|datastore)[^{}]*(?:\{[^{}]*\}[^{}]*)*\}/s',
            '',
            $rtf
        );

        // Unicode and code-page escapes.
        $rtf = (string) preg_replace_callback('/\\\\u(-?\d+)\??/', static function (array $m): string {
            $code = (int) $m[1];

            if ($code < 0) {
                $code += 65536;
            }

            return function_exists('mb_chr') ? (string) mb_chr($code, 'UTF-8') : '?';
        }, $rtf);

        $rtf = (string) preg_replace_callback("/\\\\'([0-9a-fA-F]{2})/", static function (array $m): string {
            $char = chr((int) hexdec($m[1]));
            $converted = @iconv('Windows-1252', 'UTF-8', $char);

            return $converted !== false ? $converted : $char;
        }, $rtf);

        // Protect escaped literals, then translate control words.
        $rtf = str_replace(['\\\\', '\\{', '\\}'], ["\x01", "\x02", "\x03"], $rtf);
        $rtf = str_replace(['\\par', '\\line'], ["\n\n", "\n"], $rtf);
        $rtf = str_replace('\\tab', "\t", $rtf);

        $rtf = (string) preg_replace('/\\\\[a-zA-Z]+-?\d* ?/', '', $rtf);
        $rtf = (string) preg_replace('/\\\\[^a-zA-Z]/', '', $rtf);
        $rtf = str_replace(['{', '}'], '', $rtf);
        $rtf = str_replace(["\x01", "\x02", "\x03"], ['\\', '{', '}'], $rtf);

        $rtf = str_replace("\r", '', $rtf);
        $rtf = (string) preg_replace("/\n{3,}/", "\n\n", $rtf);

        return trim($rtf);
    }
}
