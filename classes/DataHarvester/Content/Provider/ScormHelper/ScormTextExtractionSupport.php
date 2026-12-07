<?php

declare(strict_types=1);

/**
 * Shared heuristics for extracting/cleaning text from SCORM module assets (JSON/JS/PDF).
 *
 * Intentionally kept framework-agnostic and in the global namespace because the surrounding
 * codebase mixes namespaced and non-namespaced classes.
 */
final class ScormTextExtractionSupport
{
    // Individual JSON/JS asset files above this size are skipped rather than read in full - a
    // safety valve against oversized bundled libraries or data files blowing the memory limit.
    // Deliberately not configurable (unlike max_file_size_mb for uploaded files/PDFs): assets this
    // large are very unusual for CourseBuilder page/search-data JSON or hand-written JS.
    public const int MAX_ASSET_FILE_SIZE_BYTES = 5 * 1024 * 1024;

    private function __construct() {}

    public static function exceedsMaxAssetSize(string $path): bool
    {
        $size = @filesize($path);
        return $size !== false && $size > self::MAX_ASSET_FILE_SIZE_BYTES;
    }

    public static function normalizeText(string $text): string
    {
        // Normalize line breaks early.
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Replace common non-breaking / narrow spaces.
        $text = str_replace([
            "\u{00A0}", // nbsp
            "\u{2007}", // figure space
            "\u{202F}", // narrow nbsp
            "\u{200B}", // zero-width space
            "\u{FEFF}", // bom / zero-width no-break space
        ], ' ', $text);

        // Remove other control chars (keep \n).
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;

        // Collapse horizontal whitespace, but keep newlines.
        $text = preg_replace('/[ \t\f\v]+/u', ' ', $text) ?? $text;

        // Trim whitespace around newlines.
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;

        // Normalize excessive empty lines (callers may still split by \n\n).
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * @return array<string,bool>
     */
    public static function defaultIgnoredExactTexts(): array
    {
        return [
            'weiter' => true,
            'zurück' => true,
            'ok' => true,
            'schließen' => true,
            'true' => true,
            'false' => true,
            'ja' => true,
            'nein' => true,
            'menü' => true,
            'menu' => true,
            'start' => true,
            'ende' => true,
        ];
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    public static function orderTextsForBetterContext(array $texts): array
    {
        usort(
            $texts,
            static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a),
        );

        return $texts;
    }

    /**
     * @param list<string> $texts
     */
    public static function buildParagraphText(array $texts): string
    {
        $texts = self::orderTextsForBetterContext($texts);
        return implode("\n\n", $texts);
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    public static function uniqueTexts(array $texts): array
    {
        $seen = [];
        $out = [];

        foreach ($texts as $text) {
            if (!is_string($text)) {
                continue;
            }

            $key = self::normalizeForComparison($text);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $text;
        }

        return $out;
    }

    /**
     * @param array<string,bool> $ignoredExactTexts
     */
    public static function isUsefulText(string $text, array $ignoredExactTexts = []): bool
    {
        $text = self::normalizeText($text);
        if ($text === '') {
            return false;
        }

        $lower = mb_strtolower($text);
        if (isset($ignoredExactTexts[$lower])) {
            return false;
        }

        // Ignore pure punctuation / symbols / whitespace.
        if (preg_match('/^[\p{P}\p{S}\p{Z}]+$/u', $text)) {
            return false;
        }

        // Ignore numbers-only / mostly-number fragments.
        if (preg_match('/^[\p{N}\p{Z}\p{P}]+$/u', $text)) {
            return false;
        }

        // Ignore "technical" tokens (very common in exports).
        if (preg_match('/^(?:true|false|null|undefined)$/iu', $text)) {
            return false;
        }

        // Ignore lone short tokens unless they contain a strong keyword.
        $len = mb_strlen($text);
        if ($len < 3) {
            return false;
        }

        if ($len < 8 && !str_contains($text, ' ') && !self::containsStrongKeyword($text)) {
            // e.g. "OK", "DE", "A1" etc.
            return false;
        }

        // Ignore single URLs / file paths.
        if (preg_match('~^(?:https?://|www\.)\S+$~iu', $text)) {
            return false;
        }

        if (preg_match('~^\S+\.(?:png|jpe?g|gif|svg|webp|mp3|mp4|pdf|js|css|json)$~iu', $text)) {
            return false;
        }

        // Ignore extremely repetitive garbage.
        if (preg_match('/^(.)\1{9,}$/u', $text)) {
            return false;
        }

        return true;
    }

    /**
     * "Best effort" heuristic: is this string likely human-readable prose (not code/ids/paths)?
     */
    public static function looksLikeNaturalLanguage(string $text): bool
    {
        $text = self::normalizeText($text);
        if ($text === '') {
            return false;
        }

        // Reject obvious code / markup / data structures.
        if (strpbrk($text, "{}[]<>") !== false) {
            return false;
        }

        if (preg_match('/\b(function|const|let|var|return|class|import|export)\b/i', $text)) {
            return false;
        }

        if (preg_match('~\bhttps?://\S+~iu', $text)) {
            return false;
        }

        // Require some letters.
        if (!preg_match('/\p{L}/u', $text)) {
            return false;
        }

        $letters = preg_match_all('/\p{L}/u', $text, $m);
        if (!is_int($letters) || $letters < 6) {
            return false;
        }

        // Reject typical ids/tokens: snake_case, camelCase, GUIDs, etc.
        if (!str_contains($text, ' ')) {
            if (preg_match('/^[a-z0-9_\-]{8,}$/i', $text)) {
                return false;
            }

            if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $text)) {
                return false;
            }
        }

        // Needs at least two words OR a sentence-like punctuation marker.
        $wordCount = preg_match_all('/\p{L}+/u', $text, $w);
        $wordCount = is_int($wordCount) ? $wordCount : 0;

        if ($wordCount >= 2) {
            return true;
        }

        return (bool) preg_match('/[.!?…]$/u', $text);
    }

    public static function isLikelyOnlyNames(string $text): bool
    {
        $text = self::normalizeText($text);
        if ($text === '') {
            return false;
        }

        // If it contains sentence punctuation, probably not just names.
        if (preg_match('/[.!?;:]/u', $text)) {
            return false;
        }

        // Common patterns: "Max Mustermann", "Max Mustermann, Erika Muster".
        $raw = str_replace([',', '  '], [' ', ' '], $text);
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);

        $tokens = $raw === '' ? [] : explode(' ', $raw);
        $tokens = array_values(array_filter($tokens, static fn(string $t): bool => $t !== ''));

        if (count($tokens) < 2 || count($tokens) > 6) {
            return false;
        }

        $allowedPrefixes = [
            'dr', 'prof', 'prof.', 'dr.',
        ];

        $valid = 0;
        foreach ($tokens as $token) {
            $t = trim($token);
            if ($t === '') {
                continue;
            }

            $lower = mb_strtolower($t);
            if (in_array($lower, $allowedPrefixes, true)) {
                $valid++;
                continue;
            }

            // Allow hyphenated last names.
            if (preg_match('/^\p{Lu}[\p{Ll}]+(?:-\p{Lu}[\p{Ll}]+)?$/u', $t)) {
                $valid++;
                continue;
            }

            return false;
        }

        return $valid === count($tokens);
    }

    public static function containsStrongKeyword(string $text): bool
    {
        $text = mb_strtolower(self::normalizeText($text));
        if ($text === '') {
            return false;
        }

        // Keep this small and stable; it is used as a "whitelist" signal.
        $keywords = [
            'lern',
            'learning',
            'ziel',
            'kurs',
            'modul',
            'kapitel',
            'thema',
            'aufgabe',
            'frage',
            'antwort',
            'hinweis',
            'merke',
            'definition',
            'beispiel',
            'zusammenfassung',
            'achtung',
            'wichtig',
        ];

        foreach ($keywords as $kw) {
            if (preg_match('/\b' . preg_quote($kw, '/') . '/u', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $texts
     * @param array<string,bool> $ignoredExactTexts
     * @return list<string>
     */
    public static function filterTextParts(array $texts, array $ignoredExactTexts = []): array
    {
        $out = [];

        foreach ($texts as $text) {
            if (!is_string($text)) {
                continue;
            }

            $text = self::normalizeText($text);

            if (!self::isUsefulText($text, $ignoredExactTexts)) {
                continue;
            }

            // Reduce common “index / author line” noise.
            if (self::isLikelyOnlyNames($text)) {
                continue;
            }

            // Remove very short lines that look like navigation or UI.
            $lower = mb_strtolower($text);
            if (isset($ignoredExactTexts[$lower])) {
                continue;
            }

            $out[] = $text;
        }

        $out = self::uniqueTexts($out);

        // Remove parts that are fully contained in another longer part.
        // This helps against repeated headers/footers and duplicate metadata/body lines.
        $byLength = $out;
        usort($byLength, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $kept = [];
        $keptCompare = [];

        foreach ($byLength as $candidate) {
            $candCmp = self::normalizeForComparison($candidate);
            if ($candCmp === '') {
                continue;
            }

            $isSubstring = false;
            foreach ($keptCompare as $prevCmp) {
                // Only drop if candidate is significantly shorter.
                if (mb_strlen($candCmp) < 0.75 * mb_strlen($prevCmp) && str_contains($prevCmp, $candCmp)) {
                    $isSubstring = true;
                    break;
                }
            }

            if ($isSubstring) {
                continue;
            }

            $kept[] = $candidate;
            $keptCompare[] = $candCmp;
        }

        // Return in original-ish order (keep order stable by mapping back).
        $keptSet = [];
        foreach ($kept as $t) {
            $keptSet[self::normalizeForComparison($t)] = true;
        }

        $final = [];
        foreach ($out as $t) {
            if (isset($keptSet[self::normalizeForComparison($t)])) {
                $final[] = $t;
            }
        }

        return $final;
    }

    private static function normalizeForComparison(string $text): string
    {
        $text = self::normalizeText($text);
        $text = mb_strtolower($text);

        // For comparisons only: collapse punctuation and spaces.
        $text = preg_replace('/[\p{Z}\p{P}\p{S}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
