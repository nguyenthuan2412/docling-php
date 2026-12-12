<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * OCR (tesseract) resolution: binary, tessdata, language, and the actual run.
 *
 * The language is measured, not assumed - but cheaply. Candidate languages are
 * narrowed by script (Unicode blocks via OSD when non-Latin models are
 * installed), then a *single* combined pass (e.g. `-l vie+eng`) produces text,
 * and the language is read off that text in pure PHP (LanguageDetector::guess:
 * diacritics + stopwords). Because the combined pass IS the OCR result, no
 * second OCR run is needed:
 *
 *   before: 1 x OSD + 1 x candidate + 1 x candidate + ... + 1 x final
 *   now:    (0|1) x OSD + 1 x combined
 *
 * On a Latin-only install OSD is skipped entirely (one tesseract process).
 * The old mean-word-confidence probe is kept only for Ocr::explain() diagnostics.
 *
 * Overrides, in order: extra['ocr_lang'], DOCLING_OCR_LANG, then detection.
 * Use '*' to force every installed language into one pass.
 */
final class Ocr
{
    /** @var array<string,list<string>> */
    private static array $languages = [];

    /** @var array<string,string> detection cache: image signature => language */
    private static array $detected = [];

    /** Languages always considered when they are installed. */
    private const ALWAYS_CONSIDER = ['vie', 'eng'];

    private const MAX_CANDIDATES = 4;

    /** Non-language entries that tesseract lists from --list-langs. */
    private const NON_LANGUAGE = ['osd', 'equ', 'snum', 'configs', 'temp'];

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
     * OCR an image. Explicit language wins; otherwise one combined pass yields
     * both the text and (via LanguageDetector) the language - no second run.
     */
    public static function read(string $image, array $extra = [], int $timeout = 120): string
    {
        $explicit = self::explicitLanguage($extra);

        if ($explicit !== null) {
            return self::run($image, $explicit, $extra, $timeout);
        }

        $installed = self::installed(self::tessdataDir($extra));

        if ($installed === []) {
            return self::run($image, 'eng', $extra, $timeout);
        }

        $candidates = self::candidates($image, $extra, $installed);

        if (count($candidates) <= 1) {
            return self::run($image, $candidates[0] ?? 'eng', $extra, $timeout);
        }

        // One tesseract process with every candidate at once; the language is
        // read from the resulting text. This output IS the OCR result, so there
        // is no need to re-run with the winning language.
        $text = self::run($image, implode('+', $candidates), $extra, $timeout);
        $language = LanguageDetector::guess($text, $candidates)
            ?? self::defaultLanguage($candidates);

        self::remember(self::cacheKey($image), $language);

        return $text;
    }

    /**
     * OCR an image and return the text plus its mean word confidence.
     *
     * Opt-in only (heavier than read()): runs a TSV pass for the chosen
     * language. Use when you need a quality signal per page/item.
     *
     * @return array{text:string,confidence:?float,lines:list<array{text:string,confidence:?float}>}
     */
    public static function readWithConfidence(string $image, array $extra = [], int $timeout = 120): array
    {
        $language = self::explicitLanguage($extra) ?? self::languageForImage($image, $extra, $timeout);

        $command = [
            Process::which('tesseract'),
            $image,
            'stdout',
            '-l',
            $language,
            '--psm',
            (string) ($extra['ocr_psm'] ?? 3),
            '-c',
            'tessedit_create_tsv=1',
        ];

        $directory = self::tessdataDir($extra);

        if ($directory !== null) {
            $command[] = '--tessdata-dir';
            $command[] = $directory;
        }

        return self::parseTsv(Process::run($command, null, $timeout));
    }

    /**
     * @return array{text:string,confidence:?float,lines:list<array{text:string,confidence:?float}>}
     */
    private static function parseTsv(string $tsv): array
    {
        /** @var array<string,array{words:list<string>,total:float,count:int}> $lines */
        $lines = [];

        foreach (explode("\n", $tsv) as $index => $row) {
            if ($index === 0 || trim($row) === '') {
                continue;
            }

            $cells = explode("\t", $row);

            if (count($cells) < 12) {
                continue;
            }

            $word = trim($cells[11]);
            $confidence = (float) $cells[10];

            if ($word === '' || $confidence < 0) {
                continue;
            }

            $key = $cells[2] . '.' . $cells[3] . '.' . $cells[4];
            $lines[$key] ??= ['words' => [], 'total' => 0.0, 'count' => 0];
            $lines[$key]['words'][] = $word;
            $lines[$key]['total'] += $confidence;
            $lines[$key]['count']++;
        }

        $textLines = [];
        $resultLines = [];
        $total = 0.0;
        $count = 0;

        foreach ($lines as $line) {
            $lineText = implode(' ', $line['words']);
            $textLines[] = $lineText;
            $lineConfidence = $line['count'] > 0 ? round($line['total'] / $line['count'], 2) : null;
            $resultLines[] = ['text' => $lineText, 'confidence' => $lineConfidence];
            $total += $line['total'];
            $count += $line['count'];
        }

        return [
            'text' => implode("\n", $textLines),
            'confidence' => $count > 0 ? round($total / $count, 2) : null,
            'lines' => $resultLines,
        ];
    }

    /**
     * Which `-l` value wins for this image (cached per file signature).
     */
    public static function languageForImage(string $image, array $extra = [], int $timeout = 120): string
    {
        $explicit = self::explicitLanguage($extra);

        if ($explicit !== null) {
            return $explicit;
        }

        $key = self::cacheKey($image);

        if (isset(self::$detected[$key])) {
            return self::$detected[$key];
        }

        $installed = self::installed(self::tessdataDir($extra));

        if ($installed === []) {
            return self::remember($key, 'eng');
        }

        $candidates = self::candidates($image, $extra, $installed);

        if (count($candidates) <= 1) {
            return self::remember($key, $candidates[0] ?? 'eng');
        }

        $text = self::run($image, implode('+', $candidates), $extra, $timeout);
        $language = LanguageDetector::guess($text, $candidates)
            ?? self::defaultLanguage($candidates);

        return self::remember($key, $language);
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
        self::$detected = [];
    }

    /**
     * Signature for the detection cache. Uses path + size + mtime so repeated
     * conversions of the same file (common in a long-lived worker) skip the
     * probe entirely without hashing the whole image.
     */
    private static function cacheKey(string $image): string
    {
        $stat = @stat($image);

        return $stat === false
            ? $image
            : $image . '|' . $stat['size'] . '|' . $stat['mtime'];
    }

    private static function remember(string $key, string $language): string
    {
        // Bound the cache so a long-running process cannot grow without limit.
        if (count(self::$detected) >= 512) {
            self::$detected = [];
        }

        return self::$detected[$key] = $language;
    }

    /**
     * Safe fallback when the text carries no marker/stopword signal: prefer
     * English, which is the least surprising default for ambiguous Latin text.
     *
     * @param list<string> $candidates
     */
    private static function defaultLanguage(array $candidates): string
    {
        return in_array('eng', $candidates, true) ? 'eng' : ($candidates[0] ?? 'eng');
    }

    /**
     * OSD is only worth a process when the installed set can actually change
     * the answer, i.e. when a non-Latin language model is present. With a
     * Latin-only install every page would resolve to LATIN anyway.
     *
     * @param list<string> $installed
     */
    private static function needsScriptDetection(array $installed): bool
    {
        foreach ($installed as $language) {
            // Capitalised entries are script bundles (Latin, Cyrillic, HanS …),
            // not language codes; NON_LANGUAGE entries are not languages either.
            if ($language !== strtolower($language) || in_array($language, self::NON_LANGUAGE, true)) {
                continue;
            }

            if (!LanguageDetector::isLatin($language)) {
                return true;
            }
        }

        return false;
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
        // Skip the OSD process on Latin-only installations - it cannot change
        // the result and costs a full tesseract run.
        $script = self::needsScriptDetection($installed)
            ? self::osdScript($image, self::tessdataDir($extra))
            : 'LATIN';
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
