<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * Language identification without any model, in pure PHP.
 *
 * Two signals are combined:
 *
 *  - script  (Unicode blocks): Cyrillic / Arabic / Han / Hangul / Thai … maps
 *    almost one-to-one onto a tesseract language, and can be read from
 *    tesseract's own OSD output before any OCR happens.
 *  - diacritics + stopwords: within Latin script, distinctive characters
 *    (ễ ữ ạ for Vietnamese, ß for German, ř for Czech …) and a handful of
 *    function words separate the languages that share the alphabet.
 *
 * This is what lets the OCR path pick `vie` for a Vietnamese CV instead of
 * silently using `eng` and dropping every tone mark.
 */
final class LanguageDetector
{
    /**
     * script => tesseract languages, most specific first
     */
    private const SCRIPT_LANGUAGES = [
        'HAN' => ['chi_sim', 'chi_tra', 'jpn'],
        'JAPANESE' => ['jpn'],
        'HANGUL' => ['kor'],
        'CYRILLIC' => ['rus', 'ukr', 'bul', 'srp', 'mkd', 'bel'],
        'GREEK' => ['ell'],
        'ARABIC' => ['ara', 'fas', 'urd'],
        'HEBREW' => ['heb'],
        'THAI' => ['tha'],
        'DEVANAGARI' => ['hin', 'mar', 'nep'],
        'TAMIL' => ['tam'],
        'BENGALI' => ['ben'],
        'TELUGU' => ['tel'],
        'KANNADA' => ['kan'],
        'MALAYALAM' => ['mal'],
        'GUJARATI' => ['guj'],
        'GURMUKHI' => ['pan'],
        'MYANMAR' => ['mya'],
        'KHMER' => ['khm'],
        'LAO' => ['lao'],
        'SINHALA' => ['sin'],
        'ETHIOPIC' => ['amh'],
        'ARMENIAN' => ['hye'],
        'GEORGIAN' => ['kat'],
        'LATIN' => ['vie', 'eng', 'deu', 'fra', 'spa', 'por', 'ita', 'nld', 'pol', 'ces', 'tur', 'hun', 'ron', 'swe', 'fin', 'dan', 'nor', 'hrv', 'slk', 'slv', 'lit', 'lav', 'est', 'cat', 'eus', 'glg', 'ind', 'msa', 'swa'],
    ];

    /**
     * OSD prints script names like "Latin", "Han", "Cyrillic".
     */
    private const OSD_SCRIPT_MAP = [
        'LATIN' => 'LATIN',
        'CYRILLIC' => 'CYRILLIC',
        'GREEK' => 'GREEK',
        'ARABIC' => 'ARABIC',
        'HEBREW' => 'HEBREW',
        'HAN' => 'HAN',
        'HANS' => 'HAN',
        'HANT' => 'HAN',
        'JAPANESE' => 'JAPANESE',
        'KOREAN' => 'HANGUL',
        'THAI' => 'THAI',
        'DEVANAGARI' => 'DEVANAGARI',
        'TAMIL' => 'TAMIL',
        'BENGALI' => 'BENGALI',
        'TELUGU' => 'TELUGU',
        'KANNADA' => 'KANNADA',
        'MALAYALAM' => 'MALAYALAM',
        'GUJARATI' => 'GUJARATI',
        'GURMUKHI' => 'GURMUKHI',
        'MYANMAR' => 'MYANMAR',
        'KHMER' => 'KHMER',
        'LAO' => 'LAO',
        'SINHALA' => 'SINHALA',
        'ETHIOPIC' => 'ETHIOPIC',
        'ARMENIAN' => 'ARMENIAN',
        'GEORGIAN' => 'GEORGIAN',
    ];

    /**
     * Distinctive characters per Latin-script language.
     *
     * @var array<string,list<string>>
     */
    private const MARKERS = [
        'vie' => ['ă', 'â', 'đ', 'ê', 'ô', 'ơ', 'ư', 'ạ', 'ả', 'ấ', 'ầ', 'ẩ', 'ẫ', 'ậ', 'ắ', 'ằ', 'ẳ', 'ẵ', 'ặ', 'ẹ', 'ẻ', 'ẽ', 'ế', 'ề', 'ể', 'ễ', 'ệ', 'ỉ', 'ị', 'ọ', 'ỏ', 'ố', 'ồ', 'ổ', 'ỗ', 'ộ', 'ớ', 'ờ', 'ở', 'ỡ', 'ợ', 'ụ', 'ủ', 'ứ', 'ừ', 'ử', 'ữ', 'ự', 'ỳ', 'ỵ', 'ỷ', 'ỹ'],
        'deu' => ['ß', 'ä', 'ö', 'ü'],
        'fra' => ['œ', 'ç', 'à', 'â', 'è', 'ê', 'ë', 'î', 'ï', 'ô', 'ù', 'û', 'ÿ'],
        'spa' => ['ñ', '¿', '¡', 'á', 'é', 'í', 'ó', 'ú'],
        'por' => ['ã', 'õ', 'ç', 'â', 'ê', 'ô'],
        'ita' => ['à', 'è', 'é', 'ì', 'ò', 'ù'],
        'pol' => ['ą', 'ć', 'ę', 'ł', 'ń', 'ś', 'ź', 'ż'],
        'ces' => ['ř', 'ě', 'ů', 'ž', 'ý'],
        'slk' => ['ľ', 'ĺ', 'ŕ', 'ô', 'ä'],
        'tur' => ['ğ', 'ş', 'ı', 'İ'],
        'hun' => ['ő', 'ű'],
        'ron' => ['ș', 'ț', 'ă', 'â', 'î'],
        'swe' => ['å', 'ä', 'ö'],
        'dan' => ['æ', 'ø', 'å'],
        'nor' => ['æ', 'ø', 'å'],
        'hrv' => ['č', 'ć', 'đ', 'š', 'ž'],
        'slv' => ['č', 'š', 'ž'],
        'lit' => ['ą', 'č', 'ę', 'ė', 'į', 'š', 'ų', 'ū', 'ž'],
        'lav' => ['ā', 'č', 'ē', 'ģ', 'ī', 'ķ', 'ļ', 'ņ', 'š', 'ū', 'ž'],
        'est' => ['õ', 'ä', 'ö', 'ü'],
        'cat' => ['ç', 'à', 'è', 'é', 'í', 'ï', 'ò', 'ó', 'ú', 'ü'],
        'eus' => ['ñ', 'tx', 'tz'],
        'glg' => ['ñ', 'á', 'é', 'í', 'ó', 'ú'],
        'ind' => [],
        'msa' => [],
        'swa' => [],
    ];

    /**
     * Function words that are cheap to spot and highly indicative.
     *
     * @var array<string,list<string>>
     */
    private const STOPWORDS = [
        'eng' => ['the', 'and', 'of', 'to', 'is', 'with', 'for'],
        'vie' => ['và', 'của', 'là', 'các', 'cho', 'trong', 'với', 'được', 'nghiệp'],
        'deu' => ['der', 'die', 'und', 'ist', 'nicht', 'mit', 'für'],
        'fra' => ['le', 'les', 'et', 'des', 'une', 'pour', 'dans'],
        'spa' => ['el', 'los', 'las', 'una', 'para', 'con', 'por'],
        'por' => ['não', 'uma', 'para', 'com', 'dos', 'das'],
        'ita' => ['il', 'gli', 'della', 'per', 'con', 'sono'],
        'nld' => ['het', 'een', 'van', 'niet', 'met'],
        'pol' => ['jest', 'nie', 'oraz', 'dla', 'który'],
        'ces' => ['je', 'se', 'na', 'pro', 'který'],
        'tur' => ['ve', 'bir', 'için', 'olarak', 'ile'],
        'hun' => ['és', 'nem', 'hogy', 'egy'],
        'ron' => ['și', 'este', 'pentru', 'care'],
        'swe' => ['och', 'att', 'för', 'med'],
        'rus' => ['и', 'в', 'не', 'что', 'для'],
        'ukr' => ['і', 'що', 'для', 'не'],
        'ara' => ['في', 'من', 'على', 'إلى'],
        'heb' => ['של', 'את', 'על', 'עם'],
        'hin' => ['है', 'और', 'के', 'में'],
    ];

    /**
     * Dominant script of a text sample, or null when there is not enough text.
     */
    public static function script(string $text): ?string
    {
        $patterns = [
            'HANGUL' => '/\p{Hangul}/u',
            'JAPANESE' => '/[\p{Hiragana}\p{Katakana}]/u',
            'HAN' => '/\p{Han}/u',
            'CYRILLIC' => '/\p{Cyrillic}/u',
            'GREEK' => '/\p{Greek}/u',
            'ARABIC' => '/\p{Arabic}/u',
            'HEBREW' => '/\p{Hebrew}/u',
            'THAI' => '/\p{Thai}/u',
            'DEVANAGARI' => '/\p{Devanagari}/u',
            'TAMIL' => '/\p{Tamil}/u',
            'BENGALI' => '/\p{Bengali}/u',
            'TELUGU' => '/\p{Telugu}/u',
            'KANNADA' => '/\p{Kannada}/u',
            'MALAYALAM' => '/\p{Malayalam}/u',
            'GUJARATI' => '/\p{Gujarati}/u',
            'GURMUKHI' => '/\p{Gurmukhi}/u',
            'MYANMAR' => '/\p{Myanmar}/u',
            'KHMER' => '/\p{Khmer}/u',
            'LAO' => '/\p{Lao}/u',
            'SINHALA' => '/\p{Sinhala}/u',
            'ETHIOPIC' => '/\p{Ethiopic}/u',
        ];

        foreach ($patterns as $script => $pattern) {
            $count = preg_match_all($pattern, $text);

            // Han needs a few characters before it wins over Latin noise.
            if ($count !== false && $count >= 1) {
                return $script;
            }
        }

        return preg_match('/\p{Latin}/u', $text) === 1 ? 'LATIN' : null;
    }

    /**
     * Map tesseract OSD output ("Script: Latin\nScript confidence: 3.0").
     */
    public static function scriptFromOsd(string $osdOutput): ?string
    {
        if (preg_match('/^Script:\s*([A-Za-z]+)/m', $osdOutput, $matches) !== 1) {
            return null;
        }

        $name = strtoupper($matches[1]);

        return self::OSD_SCRIPT_MAP[$name] ?? null;
    }

    /**
     * Whether a tesseract language code renders Latin script. Used to decide
     * if OSD is worth running (a Latin-only install never needs it).
     */
    public static function isLatin(string $language): bool
    {
        return in_array($language, self::SCRIPT_LANGUAGES['LATIN'], true);
    }

    /**
     * Narrow the installed languages down to those that can render a script.
     *
     * @param list<string> $installed
     *
     * @return list<string>
     */
    public static function candidates(?string $script, array $installed): array
    {
        if ($installed === []) {
            return [];
        }

        $preferred = self::SCRIPT_LANGUAGES[$script ?? 'LATIN'] ?? [];
        $candidates = array_values(array_intersect($preferred, $installed));

        if ($candidates !== []) {
            return $candidates;
        }

        return array_slice($installed, 0, 3);
    }

    /**
     * Best language for a text sample, restricted to $candidates.
     *
     * @param list<string> $candidates
     */
    public static function guess(string $text, array $candidates = []): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        $pool = $candidates === [] ? array_keys(self::MARKERS + self::STOPWORDS) : $candidates;
        $lower = mb_strtolower($text);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCounts = array_count_values($words);

        $best = null;
        $bestScore = 0;

        foreach ($pool as $language) {
            $score = 0;

            foreach (self::MARKERS[$language] ?? [] as $marker) {
                $occurrences = mb_substr_count($lower, $marker);
                $score += $occurrences * 3;
            }

            foreach (self::STOPWORDS[$language] ?? [] as $stopword) {
                $score += ($wordCounts[$stopword] ?? 0) * 2;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $language;
            }
        }

        return $bestScore > 0 ? $best : null;
    }
}
