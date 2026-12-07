<?php

class ScormModuleJsTextExtractor
{
    /** @var array<string, bool> */
    private array $ignoredExactTexts;

    public function __construct(
        private readonly string $scormPath,
    ) {
        $this->ignoredExactTexts = ScormTextExtractionSupport::defaultIgnoredExactTexts();
    }


    /**
     * Extrahiert Textinhalte aus einem SCORM-Datenverzeichnis und gibt sie als Markdown zurück.
     *
     * @return string Strukturierter Markdown-String
     */
    public function extractToMarkdown(): string
    {
        $directory = $this->scormPath;

        if (!is_dir($directory)) {
            return "Verzeichnis nicht gefunden.";
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'js') {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_NATURAL);

        return $this->extractToMarkdownFromFiles($files);
    }

    /**
     * @param list<string> $jsFiles
     */
    public function extractToMarkdownFromFiles(array $jsFiles): string
    {
        if ($jsFiles === []) {
            return '';
        }

        $directory = $this->scormPath;
        $sections = '';

        foreach ($jsFiles as $filePath) {
            if (ScormTextExtractionSupport::exceedsMaxAssetSize($filePath)) {
                continue;
            }

            $fileName = basename($filePath);
            $content = file_get_contents($filePath);
            if (!is_string($content) || $content === '') {
                continue;
            }

            $extractedText = '';

            if (strpos($fileName, 'slide') === 0) {
                $extractedText = $this->processSlide($content);
            } elseif (strpos($fileName, 'quiz') === 0) {
                $extractedText = $this->processQuiz($content);
            }

            if (!empty(trim($extractedText))) {
                $sections .= "## Datei: $fileName\n\n";
                $sections .= $extractedText . "\n\n";
                $sections .= "---\n\n";
            }
        }

        if ($sections === '') {
            return '';
        }

        return "# SCORM Modul Inhalt: " . basename($directory) . "\n\n" . $sections;
    }


    /**
     * Verarbeitet slide.js Dateien
     */
    private function processSlide(string $jsContent): string
    {
        // Sucht nach dem HTML-String im loadHandler-Aufruf
        // Format: loadHandler(index, '<html>...', '{json}')
        if (preg_match("/loadHandler\s*\(\s*\d+\s*,\s*'(.*?)'\s*(?:,|\))/s", $jsContent, $matches)) {
            $html = $matches[1];
            // Entferne Escaping von Single Quotes
            $html = str_replace(["\\'", '\\"'], ["'", '"'], $html);
            return $this->cleanHtml($html);
        }
        return "";
    }

    /**
     * Verarbeitet quiz.js Dateien
     */
    private function processQuiz(string $jsContent): string
    {
        // Sucht nach der Variable quizInfo (Base64 kodiertes JSON)
        if (preg_match('/var quizInfo\s*=\s*"(.*?)";/s', $jsContent, $matches)) {
            $jsonStr = base64_decode($matches[1]);
            if ($jsonStr) {
                $data = json_decode($jsonStr, true);
                if ($data) {
                    $texts = [];
                    $this->extractTextsFromJson($data, $texts);

                    return ScormTextExtractionSupport::buildParagraphText(
                        ScormTextExtractionSupport::uniqueTexts($texts),
                    );
                }
            }
        }
        return "";
    }

    /**
     * Durchsucht das Quiz-JSON rekursiv nach HTML-Inhalten
     */
    private function extractTextsFromJson($data, &$results)
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($value) && (strpos($value, '<p') !== false || strpos($value, '<span') !== false)) {
                    $cleaned = $this->cleanHtml($value);
                    if (!empty($cleaned)) {
                        $results[] = $cleaned;
                    }
                } else {
                    $this->extractTextsFromJson($value, $results);
                }
            }
        }
    }

    /**
     * Bereinigt HTML und wandelt es in sauberen Text um
     */
    private function cleanHtml(string $html): string
    {
        // Entferne <style> und <script> Inhalte
        $html = preg_replace('/<(style|script)\b[^>]*>(.*?)<\/\1>/is', '', $html);

        // Ersetze Divs/Absätze durch Zeilenumbrüche für bessere Struktur
        $html = str_replace(['</div>', '</p>', '<br>', '<br/>'], "\n", $html);

        // Entferne alle restlichen Tags
        $text = strip_tags($html);

        // HTML Entities dekodieren (z.B. &quot; -> ")
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Bereinige Whitespaces + filtere UI-Junk/Artefakte (shared helper)
        $lines = preg_split('/\n+/u', $text) ?: [];
        $parts = [];

        foreach ($lines as $line) {
            $line = ScormTextExtractionSupport::normalizeText($line);
            if ($line === '') {
                continue;
            }

            $parts[] = $line;
        }

        $parts = ScormTextExtractionSupport::filterTextParts($parts, $this->ignoredExactTexts);

        return ScormTextExtractionSupport::buildParagraphText($parts);

    }
}
