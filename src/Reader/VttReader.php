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
 * WebVTT (video subtitles / transcripts) reader.
 *
 * Each cue becomes a paragraph; the cue start time is kept in prov so you can
 * map text back to the media timeline.
 */
final class VttReader implements ReaderInterface
{
    public function name(): string
    {
        return 'vtt';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'vtt';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new ConversionException(sprintf('Unable to read "%s".', $path));
        }

        $cueStart = null;
        $buffer = [];
        $index = 0;

        $flush = function () use (&$buffer, &$cueStart, &$index, $doc): void {
            if ($buffer === []) {
                $cueStart = null;
                return;
            }

            $text = trim(implode(' ', $buffer));
            $buffer = [];

            if ($text === '') {
                $cueStart = null;
                return;
            }

            // strip inline cue tags such as <v Roger> or <00:00:01.000>
            $text = (string) preg_replace('/<[^>]+>/u', '', $text);
            $text = (string) preg_replace('/\s+/u', ' ', $text);

            $doc->addText(
                $text,
                TextItem::LABEL_PARAGRAPH,
                0,
                null,
                $cueStart === null ? [] : [['timestamp' => $cueStart]]
            );

            $index++;
            $cueStart = null;
        };

        while (($line = fgets($handle)) !== false) {
            $trimmed = trim(rtrim($line, "\r\n"));

            if ($trimmed === '') {
                $flush();
                continue;
            }

            if (str_starts_with($trimmed, 'WEBVTT') || preg_match('/^(NOTE|STYLE|REGION)\b/', $trimmed) === 1) {
                $flush();
                continue;
            }

            if (preg_match('/^(\d{2}:\d{2}:\d{2}\.\d{3})\s+-->/', $trimmed, $m) === 1) {
                $flush();
                $cueStart = $m[1];
                continue;
            }

            if (preg_match('/^\d+$/', $trimmed) === 1) {
                // cue identifier
                continue;
            }

            if ($cueStart !== null) {
                $buffer[] = $trimmed;
            }
        }

        $flush();
        fclose($handle);

        if ($doc->isEmpty()) {
            throw new ConversionException('WebVTT file contained no cues.');
        }
    }
}
