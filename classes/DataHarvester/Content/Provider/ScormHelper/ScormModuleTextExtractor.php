<?php

declare(strict_types=1);

/**
 * Orchestrates SCORM text extraction with a single directory traversal.
 *
 * Goal: keep the file-walking logic out of `ScormContentProvider` and avoid walking
 * the SCORM directory multiple times.
 */
final class ScormModuleTextExtractor
{
    public function __construct(
        private readonly string $scormPath,
        private readonly string $language = 'de',
        // Overall cap (in characters) on the extracted text, checked between the json/js/pdf
        // extraction stages so we don't keep extracting once we already have enough content.
        // null/0 = no limit.
        private readonly ?int $maxContentChars = null,
        // Files above this size are skipped by the PDF extractor instead of being parsed, to
        // avoid a single large PDF exhausting the memory limit on its own. null = no limit.
        private readonly ?int $maxPdfFileSizeBytes = null,
    ) {}

    public function extractRawContent(): string
    {
        if (!is_dir($this->scormPath)) {
            return '';
        }

        $iterator = new \RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->scormPath, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var list<string> $pageFiles */
        $pageFiles = [];

        /** @var list<string> $searchDataFiles */
        $searchDataFiles = [];

        /** @var list<string> $jsFiles */
        $jsFiles = [];

        /** @var list<string> $pdfFiles */
        $pdfFiles = [];

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            $ext = strtolower($file->getExtension());

            if ($ext === 'pdf') {
                $pdfFiles[] = $path;
                continue;
            }

            if ($ext === 'js') {
                $jsFiles[] = $path;
                continue;
            }

            if ($ext !== 'json') {
                continue;
            }

            $normPath = str_replace('\\', '/', $path);
            $base = basename($normPath);

            if (str_starts_with($base, 'searchdata') && str_ends_with($base, '.json')) {
                $searchDataFiles[] = $path;
            }

            // CourseBuilder pages are usually located below a "pages" folder.
            if (str_contains($normPath, '/pages/')) {
                $pageFiles[] = $path;
            }
        }

        sort($pageFiles, SORT_NATURAL);
        sort($searchDataFiles, SORT_NATURAL);
        sort($jsFiles, SORT_NATURAL);
        sort($pdfFiles, SORT_NATURAL);

        $raw = '';

        if ($pageFiles !== [] || $searchDataFiles !== []) {
            $jsonExtractor = new ScormModuleJsonTextExtractor($this->scormPath, $this->language);
            $raw .= $jsonExtractor->extractFullTextFromFiles($pageFiles, $searchDataFiles);
        }

        // A SCORM package can bundle hundreds of small files; none individually oversized, but
        // unbounded in aggregate. Stop pulling in more once we already have enough content rather
        // than risking the memory limit regardless of how many files are left.
        if ($this->hasEnoughContent($raw)) {
            return $this->truncate($raw);
        }

        if ($jsFiles !== []) {
            $jsExtractor = new ScormModuleJsTextExtractor($this->scormPath);
            $raw .= $jsExtractor->extractToMarkdownFromFiles($jsFiles);
        }

        if ($this->hasEnoughContent($raw)) {
            return $this->truncate($raw);
        }

        if ($pdfFiles !== []) {
            $pdfExtractor = new ScormModulePDFExtractor($this->scormPath, $this->maxPdfFileSizeBytes);
            $raw .= $pdfExtractor->extractToMarkdownFromFiles($pdfFiles);
        }

        return $this->truncate($raw);
    }

    private function hasEnoughContent(string $raw): bool
    {
        return $this->maxContentChars !== null
            && $this->maxContentChars > 0
            && mb_strlen($raw) >= $this->maxContentChars;
    }

    private function truncate(string $raw): string
    {
        if ($this->maxContentChars === null || $this->maxContentChars <= 0) {
            return $raw;
        }

        return mb_substr($raw, 0, $this->maxContentChars);
    }
}
