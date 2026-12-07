<?php

declare(strict_types=1);

final class ScormModuleJsonTextExtractor
{
    private const string DEFAULT_LANGUAGE = 'de';

    /** @var array<string, bool> */
    private array $ignoredExactTexts;

    /** @var list<string> */
    private array $priorityKeys = [
        'speaktext',
        'headline',
        'title',
        'question',
        'instruction',
        'feedback',
        'description',
        'caption',
        'text',
        'value',
        'label',
    ];

    private ?string $resolvedModulePath = null;
    private ?string $resolvedPagesPath = null;
    private ?string $resolvedSearchDataPath = null;

    public function __construct(
        private readonly string $scormPath,
        private readonly string $language = self::DEFAULT_LANGUAGE,
    ) {
        $this->ignoredExactTexts = ScormTextExtractionSupport::defaultIgnoredExactTexts();
    }

    public function getResolvedModulePath(): ?string
    {
        if ($this->resolvedModulePath !== null) {
            return $this->resolvedModulePath;
        }

        $candidates = [];

        if (is_dir($this->scormPath)) {
            $candidates[] = rtrim($this->scormPath, '/');
        }

        if (is_dir($this->scormPath . '/module')) {
            $moduleDirs = glob($this->scormPath . '/module/*', GLOB_ONLYDIR);
            if (is_array($moduleDirs)) {
                foreach ($moduleDirs as $dir) {
                    $candidates[] = $dir;
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ($this->looksLikeCourseBuilderModuleDir($candidate)) {
                $this->resolvedModulePath = $candidate;
                return $this->resolvedModulePath;
            }
        }

        foreach ($candidates as $candidate) {
            if (is_dir($candidate . '/pages') || is_file($candidate . '/structure.json')) {
                $this->resolvedModulePath = $candidate;
                return $this->resolvedModulePath;
            }
        }

        return null;
    }

    public function getResolvedPagesPath(): ?string
    {
        if ($this->resolvedPagesPath !== null) {
            return $this->resolvedPagesPath;
        }

        $modulePath = $this->getResolvedModulePath();
        if ($modulePath === null) {
            return null;
        }

        $preferred = $modulePath . '/pages/' . $this->language;
        if (is_dir($preferred)) {
            $this->resolvedPagesPath = $preferred;
            return $this->resolvedPagesPath;
        }

        $fallbackLanguageDirs = glob($modulePath . '/pages/*', GLOB_ONLYDIR);
        if (is_array($fallbackLanguageDirs)) {
            foreach ($fallbackLanguageDirs as $dir) {
                $jsonFiles = glob($dir . '/*.json');
                if (is_array($jsonFiles) && $jsonFiles !== []) {
                    $this->resolvedPagesPath = $dir;
                    return $this->resolvedPagesPath;
                }
            }
        }

        return null;
    }

    public function getResolvedSearchDataPath(): ?string
    {
        if ($this->resolvedSearchDataPath !== null) {
            return $this->resolvedSearchDataPath;
        }

        $modulePath = $this->getResolvedModulePath();
        if ($modulePath === null) {
            return null;
        }

        $preferred = $modulePath . '/searchdata_' . $this->language . '.json';
        if (is_file($preferred)) {
            $this->resolvedSearchDataPath = $preferred;
            return $this->resolvedSearchDataPath;
        }

        $fallbacks = glob($modulePath . '/searchdata*.json');
        if (is_array($fallbacks) && $fallbacks !== []) {
            sort($fallbacks);
            $this->resolvedSearchDataPath = $fallbacks[0];
            return $this->resolvedSearchDataPath;
        }

        return null;
    }

    /**
     * @return list<array{
     *     node_id: string,
     *     text: string,
     *     text_parts: list<string>,
     *     page_file: string|null
     * }>
     */
    public function extractPageDocuments(): array
    {
        $pagesPath = $this->getResolvedPagesPath();
        $searchDataPath = $this->getResolvedSearchDataPath();

        $searchTextsByNode = $this->loadSearchTextsByNode($searchDataPath);
        $pageFiles = $this->findPageFiles($pagesPath);

        $nodeMap = [];

        foreach ($pageFiles as $pageFile) {
            $nodeId = pathinfo($pageFile, PATHINFO_FILENAME);
            $json = $this->loadJsonFile($pageFile);

            if (!is_array($json)) {
                continue;
            }

            $priorityTexts = [];
            $secondaryTexts = [];

            $this->collectTextsRecursive($json, $priorityTexts, $secondaryTexts);

            $texts = array_merge(
                $this->uniqueTexts($priorityTexts),
                $this->uniqueTexts($secondaryTexts),
                $this->uniqueTexts($searchTextsByNode[$nodeId] ?? []),
            );

            $texts = $this->filterTextPartsForPage($texts);

            if ($texts === []) {
                continue;
            }

            $nodeMap[$nodeId] = [
                'node_id' => $nodeId,
                'text' => $this->buildPageText($texts),
                'text_parts' => $texts,
                'page_file' => $pageFile,
            ];
        }

        foreach ($searchTextsByNode as $nodeId => $texts) {
            if (isset($nodeMap[$nodeId])) {
                continue;
            }

            $texts = $this->filterTextPartsForPage($texts);

            if ($texts === []) {
                continue;
            }

            $nodeMap[$nodeId] = [
                'node_id' => $nodeId,
                'text' => $this->buildPageText($texts),
                'text_parts' => $texts,
                'page_file' => null,
            ];
        }

        return array_values($nodeMap);
    }

    /**
     * Variant for callers that already walked the SCORM directory and collected candidate JSON files.
     *
     * @param list<string> $pageFiles JSON files located somewhere below a "pages" directory.
     * @param list<string> $searchDataFiles searchdata*.json files.
     */
    public function extractFullTextFromFiles(array $pageFiles, array $searchDataFiles): string
    {
        if ($pageFiles === [] && $searchDataFiles === []) {
            return '';
        }

        sort($pageFiles, SORT_NATURAL);
        sort($searchDataFiles, SORT_NATURAL);

        // Merge searchdata_* texts across all matching files.
        $searchTextsByNode = [];
        foreach ($searchDataFiles as $searchDataFile) {
            $map = $this->loadSearchTextsByNode($searchDataFile);
            foreach ($map as $nodeId => $texts) {
                if (!isset($searchTextsByNode[$nodeId])) {
                    $searchTextsByNode[$nodeId] = [];
                }

                $searchTextsByNode[$nodeId] = $this->uniqueTexts(
                    array_merge($searchTextsByNode[$nodeId], $texts),
                );
            }
        }

        $parts = [];
        $seenNodes = [];

        foreach ($pageFiles as $pageFile) {
            $nodeId = pathinfo($pageFile, PATHINFO_FILENAME);
            $json = $this->loadJsonFile($pageFile);

            if (!is_array($json)) {
                continue;
            }

            $priorityTexts = [];
            $secondaryTexts = [];

            $this->collectTextsRecursive($json, $priorityTexts, $secondaryTexts);

            $texts = array_merge(
                $this->uniqueTexts($priorityTexts),
                $this->uniqueTexts($secondaryTexts),
                $this->uniqueTexts($searchTextsByNode[$nodeId] ?? []),
            );

            $texts = $this->filterTextPartsForPage($texts);

            if ($texts === []) {
                continue;
            }

            $parts[] = $this->buildPageText($texts);
            $seenNodes[$nodeId] = true;
        }

        // Keep search-only nodes as fallback.
        foreach ($searchTextsByNode as $nodeId => $texts) {
            if (isset($seenNodes[$nodeId])) {
                continue;
            }

            $texts = $this->filterTextPartsForPage($texts);

            if ($texts === []) {
                continue;
            }

            $parts[] = $this->buildPageText($texts);
        }

        $text = implode("\n\n", $parts);
        return strip_tags($text);
    }

    public function extractFullText(): string
    {
        $documents = $this->extractPageDocuments();
        $parts = [];

        foreach ($documents as $document) {
            $parts[] = $document['text'];
        }

        $text = implode("\n\n", $parts);
        return strip_tags($text);
    }


    public function extractDescriptionSeed(int $maxPages = 12): string
    {
        $documents = $this->extractPageDocuments();
        if ($documents === []) {
            return '';
        }

        $selected = array_slice($documents, 0, $maxPages);
        $parts = [];

        foreach ($selected as $document) {
            $parts[] = $document['text'];
        }

        return implode("\n\n", $parts);
    }

    private function looksLikeCourseBuilderModuleDir(string $path): bool
    {
        return is_dir($path . '/pages')
            || is_file($path . '/structure.json')
            || is_file($path . '/triggers.json')
            || is_file($path . '/searchdata_de.json')
            || is_file($path . '/searchdata_en_GB.json');
    }

    /**
     * @return list<string>
     */
    private function findPageFiles(?string $pagesPath): array
    {
        if ($pagesPath === null || !is_dir($pagesPath)) {
            return [];
        }

        $files = glob($pagesPath . '/*.json');
        if (!is_array($files) || $files === []) {
            return [];
        }

        sort($files);

        return $files;
    }

    /**
     * @return array<string, list<string>>
     */
    private function loadSearchTextsByNode(?string $searchDataPath): array
    {
        if ($searchDataPath === null || !is_file($searchDataPath)) {
            return [];
        }

        $json = $this->loadJsonFile($searchDataPath);
        if (!is_array($json)) {
            return [];
        }

        $result = [];

        foreach ($json as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $nodeId = $entry['data']['nodeId'] ?? null;
            $value = $entry['value'] ?? null;

            if (!is_string($nodeId) || !is_string($value)) {
                continue;
            }

            $value = $this->normalizeText($value);

            if (!$this->isUsefulText($value) || $this->isLikelyUiJunk($value)) {
                continue;
            }

            if (
                mb_strlen($value) < 80
                && $this->isLikelyOnlyNames($value)
                && !$this->containsStrongKeyword($value)
            ) {
                continue;
            }

            $result[$nodeId][] = $value;
        }

        foreach ($result as $nodeId => $texts) {
            $result[$nodeId] = $this->uniqueTexts($texts);
        }

        return $result;
    }

    /**
     * @param list<string> $priorityTexts
     * @param list<string> $secondaryTexts
     */
    private function collectTextsRecursive(mixed $data, array &$priorityTexts, array &$secondaryTexts): void
    {
        if (!is_array($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $normalized = $this->normalizeText($value);

                if (!$this->isUsefulText($normalized) || $this->isLikelyUiJunk($normalized)) {
                    continue;
                }

                if (
                    mb_strlen($normalized) < 80
                    && $this->isLikelyOnlyNames($normalized)
                    && !$this->containsStrongKeyword($normalized)
                ) {
                    continue;
                }

                $keyName = is_string($key) ? mb_strtolower($key) : '';

                if (in_array($keyName, $this->priorityKeys, true)) {
                    $priorityTexts[] = $normalized;
                } elseif ($this->looksLikeNaturalLanguage($normalized) || $this->containsStrongKeyword($normalized)) {
                    $secondaryTexts[] = $normalized;
                }

                continue;
            }

            if (is_array($value)) {
                $this->collectTextsRecursive($value, $priorityTexts, $secondaryTexts);
            }
        }
    }

    private function normalizeText(string $text): string
    {
        return ScormTextExtractionSupport::normalizeText($text);
    }

    private function isUsefulText(string $text): bool
    {
        return ScormTextExtractionSupport::isUsefulText($text, $this->ignoredExactTexts);
    }

    private function looksLikeNaturalLanguage(string $text): bool
    {
        return ScormTextExtractionSupport::looksLikeNaturalLanguage($text);
    }


    /**
     * @param list<string> $texts
     * @return list<string>
     */
    private function filterTextPartsForPage(array $texts): array
    {
        return ScormTextExtractionSupport::filterTextParts($texts, $this->ignoredExactTexts);
    }

    private function isLikelyUiJunk(string $text): bool
    {
        return isset($this->ignoredExactTexts[mb_strtolower(trim($text))]);
    }

    private function isLikelyOnlyNames(string $text): bool
    {
        return ScormTextExtractionSupport::isLikelyOnlyNames($text);
    }

    private function containsStrongKeyword(string $text): bool
    {
        return ScormTextExtractionSupport::containsStrongKeyword($text);
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    private function uniqueTexts(array $texts): array
    {
        return ScormTextExtractionSupport::uniqueTexts($texts);
    }


    /**
     * @param list<string> $texts
     */
    private function buildPageText(array $texts): string
    {
        return ScormTextExtractionSupport::buildParagraphText($texts);
    }

    /**
     * @return array<mixed>|null
     */
    private function loadJsonFile(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        if (ScormTextExtractionSupport::exceedsMaxAssetSize($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            return null;
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : null;
    }
}
