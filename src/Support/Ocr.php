<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * OCR (tesseract) resolution: binary, tessdata, language, and the actual run.
 *
 * The language is measured, not assumed. Candidate languages are narrowed by
 * script (tesseract OSD + Unicode blocks), then each candidate OCRs the page
 * once and the winner is the one with the highest mean word confidence from
 * tesseract's TSV output:
 *
 *   Vietnamese CV      vie 85.6  > eng 75.7 > ukr 42.8 > rus 37.7   -> vie
 *   Russian sample     rus 96.9  > vie 56.3 > eng 54.7              -> rus
 *
 * OSD alone is not trusted: it reported "Script: Cyrillic" with confidence
 * 0.56 for that Vietnamese CV, which produced pure garbage.
 *
 * Overrides, in order: extra['ocr_lang'], DOCLING_OCR_LANG, then detection.
 * Use '*' to force every installed language into one pass.
 */
final class Ocr
{
    /** @var array<string,list<string>> */
    private static array $languages = [];

    /** Languages always considered when they are installed. */
    private const ALWAYS_CONSIDER = ['vie', 'eng'];

    private const MAX_CANDIDATES = 4;

    public static function available(): bool
    {
        return Process::available('tesseract');
    }

    public static function tessdataDir(array $extra = []): ?string
    {
        $candidates = [
            $extra['tessdata_dir'] ?? null,
            getenv('DOCLING_TESSDATA') ?: null,
            getcwd() . DIRECTORY_SEPARATOR . '.tessdata',
        ];

        foreach ($candidates as $directory) {
            if (is_string($directory) && $directory !== '' && is_dir($directory)) {
                return rtrim($directory, DIRECTORY_SEPARATOR);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function installed(?string $tessdataDir = null): array
    {
        if (!self::available()) {
            return [];
        }

        $key = $tessdataDir ?? 'system';

        if (isset(self::$languages[$key])) {
            return self::$languages[$key];
        }

        $command = [Process::which('tesseract'), '--list-langs'];

        if ($tessdataDir !== null) {
            $command[] = '--tessdata-dir';
            $command[] = $tessdataDir;
        }

        try {
            $output = Process::run($command, null, 20);
        } catch (\Throwable) {
            return self::$languages[$key] = [];
        }

        $languages = [];

        foreach (explode("\n", $output) as $line) {
            $line = trim($line);

            if ($line === '' || stripos($line, 'list of available') !== false) {
                continue;
            }

            $languages[] = $line;
        }

        return self::$languages[$key] = $languages;
    }

    /**
     * @return list<string>
     */
    public static function command(string $image, string $language, array $extra = []): array
    {
        $command = [
            Process::which('tesseract'),
            $image,
            'stdout',
            '-l',
            $language,
            '--psm',
            (string) ($extra['ocr_psm'] ?? 3),
        ];

        $directory = self::tessdataDir($extra);

        if ($directory !== null) {
            $command[] = '--tessdata-dir';
            $command[] = $directory;
        }

        return $command;
    }

    /**
     * OCR an image: detect the language, then run once with it.
     */
    public static function read(string $image, array $extra = [], int $timeout = 120): string
    {
        return self::run($image, self::languageForImage($image, $extra, $timeout), $extra, $timeout);
    }

    /**
     * Which `-l` value wins for this image.
     */
    public static function languageForImage(string $image, array $extra = [], int $timeout = 120): string
    {
        $explicit = self::explicitLanguage($extra);

        if ($explicit !== null) {
            return $explicit;
        }

        $installed = self::installed(self::tessdataDir($extra));

        if ($installed === []) {
            return 'eng';
        }

        $candidates = self::candidates($image, $extra, $installed);

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $scores = self::score($image, $candidates, $extra, $timeout);

        if ($scores === []) {
            return $candidates[0];
        }

        arsort($scores);

        return (string) array_key_first($scores);
    }

    /**
     * Diagnostics: candidates, per-language confidence, winner.
     *
     * @return array{script:?string,installed:list<string>,candidates:list<string>,scores:array<string,float>,language:string,tessdata:?string}
     */
    public static function explain(string $image, array $extra = [], int $timeout = 120): array
    {
        $directory = self::tessdataDir($extra);
        $installed = self::installed($directory);
        $candidates = $installed === [] ? [] : self::candidates($image, $extra, $installed);
        $scores = $candidates === [] ? [] : self::score($image, $candidates, $extra, $timeout);
        arsort($scores);

        return [
            'script' => self::osdScript($image, $directory),
            'installed' => $installed,
            'candidates' => $candidates,
            'scores' => $scores,
            'language' => self::languageForImage($image, $extra, $timeout),
            'tessdata' => $directory,
        ];
    }

    public static function summary(array $extra = []): string
    {
        if (!self::available()) {
            return 'MISSING (image/scan OCR)';
        }

        $directory = self::tessdataDir($extra);
        $installed = self::installed($directory);

        // tesseract lists script bundles (Latin, Cyrillic, HanS …) next to the
        // real language codes; show the codes first because they are what users
        // pass to --ocr-lang.
        $primary = array_values(array_filter(
            $installed,
            static fn (string $language): bool => $language === strtolower($language)
        ));

        return sprintf(
            '%s | %d model(s)%s',
            Process::which('tesseract'),
            count($installed),
            $primary === [] ? '' : ': ' . implode(',', array_slice($primary, 0, 12)) . (count($primary) > 12 ? ',…' : '')
        );
    }

    public static function reset(): void
    {
        self::$languages = [];
    }

    private static function explicitLanguage(array $extra): ?string
    {
        $explicit = $extra['ocr_lang'] ?? (getenv('DOCLING_OCR_LANG') ?: null);

        if (!is_string($explicit) || trim($explicit) === '') {
            return null;
        }

        $explicit = trim($explicit);

        if ($explicit !== '*') {
            return $explicit;
        }

        $installed = self::installed(self::tessdataDir($extra));

        return $installed === [] ? 'eng' : implode('+', $installed);
    }

    /**
     * Candidate languages: script-derived first, then the usual multilingual pair.
     *
     * @param list<string> $installed
     *
     * @return list<string>
     */
    private static function candidates(string $image, array $extra, array $installed): array
    {
        $script = self::osdScript($image, self::tessdataDir($extra));
        $candidates = [];

        foreach (LanguageDetector::candidates($script, $installed) as $language) {
            if (count($candidates) >= 2) {
                break;
            }

            $candidates[] = $language;
        }

        foreach (self::ALWAYS_CONSIDER as $language) {
            if (in_array($language, $installed, true) && !in_array($language, $candidates, true)) {
                $candidates[] = $language;
            }
        }

        if ($candidates === []) {
            $candidates = array_slice($installed, 0, self::MAX_CANDIDATES);
        }

        return array_slice(array_values(array_unique($candidates)), 0, self::MAX_CANDIDATES);
    }

    /**
     * Mean word confidence per language.
     *
     * @param list<string> $candidates
     *
     * @return array<string,float>
     */
    private static function score(string $image, array $candidates, array $extra, int $timeout): array
    {
        $scores = [];

        foreach ($candidates as $language) {
            $scores[$language] = round(self::meanConfidence($image, $language, $extra, $timeout), 2);
        }

        return $scores;
    }

    /**
     * tesseract TSV gives per-word confidence; its mean is a language signal.
     */
    private static function meanConfidence(string $image, string $language, array $extra, int $timeout): float
    {
        foreach ([3, 6] as $psm) {
            $command = [
                Process::which('tesseract'),
                $image,
                'stdout',
                '-l',
                $language,
                '--psm',
                (string) $psm,
                '-c',
                'tessedit_create_tsv=1',
            ];

            $directory = self::tessdataDir($extra);

            if ($directory !== null) {
                $command[] = '--tessdata-dir';
                $command[] = $directory;
            }

            try {
                $output = Process::run($command, null, $timeout);
            } catch (\Throwable) {
                continue;
            }

            $total = 0.0;
            $words = 0;

            foreach (explode("\n", $output) as $index => $line) {
                if ($index === 0 || trim($line) === '') {
                    continue;
                }

                $cells = explode("\t", $line);

                if (count($cells) < 12) {
                    continue;
                }

                $confidence = (float) $cells[10];
                $word = trim($cells[11]);

                if ($word === '' || $confidence < 0) {
                    continue;
                }

                $total += $confidence;
                $words++;
            }

            if ($words > 0) {
                return $total / $words;
            }
        }

        return 0.0;
    }

    private static function run(string $image, string $language, array $extra, int $timeout): string
    {
        $text = Process::run(self::command($image, $language, $extra), null, $timeout);

        // psm 3 reports "Empty page" for sparse content (one line of Hangul, a
        // cropped figure, a stamp). Retry with a single uniform block.
        if (trim($text) === '' && (int) ($extra['ocr_psm'] ?? 3) !== 6) {
            $retry = $extra;
            $retry['ocr_psm'] = 6;

            $text = Process::run(self::command($image, $language, $retry), null, $timeout);
        }

        return $text;
    }

    private static function osdScript(string $image, ?string $directory): ?string
    {
        $command = [Process::which('tesseract'), $image, 'stdout', '--psm', '0'];

        if ($directory !== null) {
            $command[] = '--tessdata-dir';
            $command[] = $directory;
        }

        try {
            $output = Process::run($command, null, 30);
        } catch (\Throwable) {
            return null;
        }

        return LanguageDetector::scriptFromOsd($output);
    }
}
