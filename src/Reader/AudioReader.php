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
 * Audio transcription (WAV / MP3 / M4A / FLAC / OGG).
 *
 * Speech recognition needs an ASR model, which PHP cannot run natively. Two
 * supported routes:
 *
 *   1. whisper.cpp CLI  — set $options->extra['whisper_model'] to a .bin model
 *                         path (and optionally 'whisper_bin')
 *   2. docling-serve    — leave this reader to throw; Converter escalates to
 *                         the ML driver, which transcribes with Whisper
 */
final class AudioReader implements ReaderInterface
{
    public function name(): string
    {
        return 'audio';
    }

    public function supports(string $path): bool
    {
        return in_array(Mime::extension($path), ['wav', 'mp3', 'm4a', 'flac', 'ogg'], true);
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        $model = $options->extra['whisper_model'] ?? null;
        $binary = $options->extra['whisper_bin'] ?? null;

        if (is_string($binary) && $binary !== '') {
            $candidate = Process::which($binary);
        } else {
            $candidate = Process::which('whisper-cli') ?? Process::which('whisper-cpp') ?? Process::which('whisper');
        }

        if ($candidate === null || !is_string($model) || !is_file($model)) {
            throw new ConversionException(
                'Audio needs an ASR backend. Provide ConvertOptions::withExtra(["whisper_model" => "/path/model.bin"]) '
                . 'with whisper.cpp installed, or configure DOCLING_SERVE_URL so the ML driver transcribes it.'
            );
        }

        $text = Process::run([
            $candidate,
            '-m', $model,
            '-f', $real,
            '-nt',          // no timestamps in output
            '--output-txt',
            '-of', (string) tempnam(sys_get_temp_dir(), 'docling-asr-'),
        ], null, max(300, $options->timeout));

        $text = trim($text);

        if (str_contains($text, '[') && !str_contains($text, ' ')) {
            // whisper.cpp wrote a base path instead of text; not fatal, but empty
            $text = '';
        }

        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph !== '') {
                $doc->addText($paragraph, TextItem::LABEL_PARAGRAPH);
            }
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('Audio transcription produced no text.');
        }
    }
}
