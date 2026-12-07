<?php

declare(strict_types=1);

use Smalot\PdfParser\Document;
use Smalot\PdfParser\Encoding\PDFDocEncoding;
use Smalot\PdfParser\Parser;

final class ScormModulePDFExtractor
{
    /** @var array<string, bool> */
    private array $ignoredExactTexts;

    /**
     * Reihenfolge ist relevant: früher = eher "description seed" relevant.
     * @var list<string>
     */
    private array $priorityMetaKeys = [
        'Title',
        'Subject',
        'Keywords',
    ];

    private ?Parser $parser = null;

    public function __construct(
        private readonly string $scormPath,
        // PDFs above this size are skipped instead of parsed - Smalot can use many times a PDF's
        // file size in memory while parsing it. null = no limit.
        private readonly ?int $maxFileSizeBytes = null,
    ) {
        $this->ignoredExactTexts = ScormTextExtractionSupport::defaultIgnoredExactTexts();
    }

    /**
     * Extrahiert Textinhalte aus PDF-Dateien in einem SCORM-Datenverzeichnis und gibt sie als Markdown zurück.
     *
     * Keine Daten => "ignorieren" => leerer String.
     */
    public function extractToMarkdown(): string
    {
        $directory = $this->scormPath;

        if (!is_dir($directory)) {
            return '';
        }

        $iterator = new \RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if (strtolower($file->getExtension()) === 'pdf') {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_NATURAL);

        return $this->extractToMarkdownFromFiles($files);
    }

    /**
     * @param list<string> $pdfFiles
     */
    public function extractToMarkdownFromFiles(array $pdfFiles): string
    {
        if ($pdfFiles === []) {
            return '';
        }

        $directory = $this->scormPath;

        $documents = $this->extractPdfDocuments($pdfFiles);
        if ($documents === []) {
            return '';
        }

        $markdown = "# SCORM Modul Inhalt: " . basename($directory) . "\n\n";

        foreach ($documents as $document) {
            $markdown .= "## Datei: " . $document['file_name'] . "\n\n";
            $markdown .= $document['text'] . "\n\n";
            $markdown .= "---\n\n";
        }

        return $markdown;
    }


    /**
     * @param list<string> $pdfFiles
     * @return list<array{file_path:string, file_name:string, text:string, text_parts:list<string>}>
     */
    private function extractPdfDocuments(array $pdfFiles): array
    {
        $result = [];

        foreach ($pdfFiles as $filePath) {
            $doc = $this->parsePdf($filePath);
            if (!$doc instanceof Document) {
                continue;
            }

            $textParts = [];

            $metaParts = $this->extractMetadataTextParts($doc);
            if ($metaParts !== []) {
                $textParts = array_merge($textParts, $metaParts);
            }

            $bodyParts = $this->extractBodyTextParts($doc);
            if ($bodyParts !== []) {
                $textParts = array_merge($textParts, $bodyParts);
            }

            $textParts = $this->filterTextPartsForPdf($textParts);

            if ($textParts === []) {
                continue;
            }

            $result[] = [
                'file_path' => $filePath,
                'file_name' => basename($filePath),
                'text' => $this->buildPdfText($textParts),
                'text_parts' => $textParts,
            ];
        }

        return $result;
    }

    private function getParser(): Parser
    {
        if ($this->parser instanceof Parser) {
            return $this->parser;
        }

        $this->parser = new Parser([], \AiConnect\DataHarvester\Config::buildPdfParserConfig());
        return $this->parser;
    }

    private function parsePdf(string $pdfPath): ?Document
    {
        if (!is_file($pdfPath)) {
            return null;
        }

        if ($this->maxFileSizeBytes !== null && $this->maxFileSizeBytes > 0) {
            $size = @filesize($pdfPath);
            if ($size !== false && $size > $this->maxFileSizeBytes) {
                return null;
            }
        }

        try {
            return $this->getParser()->parseFile($pdfPath);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function extractMetadataTextParts(Document $document): array
    {
        $details = $document->getDetails();
        if ($details === []) {
            return [];
        }

        $parts = [];

        foreach ($this->priorityMetaKeys as $key) {
            $value = $details[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }

            $value = $this->ensureUtf8($value);
            $value = $this->normalizeText($value);

            if (!$this->isUsefulText($value)) {
                continue;
            }

            // Metadaten als normaler Textpart (ohne "Title:" prefix), damit Filter/Dedupe wirken.
            $parts[] = $value;
        }

        return $this->uniqueTexts($parts);
    }

    /**
     * @return list<string>
     */
    private function extractBodyTextParts(Document $document): array
    {
        $text = (string) $document->getText();
        $text = $this->normalizeText($text);

        if ($text === '') {
            return [];
        }

        // Schutz vor extrem großen Outputs (kaputte/ungewöhnliche PDFs)
        if (mb_strlen($text) > 500_000) {
            $text = mb_substr($text, 0, 500_000);
        }

        // PDFParser liefert häufig Zeilenumbrüche; wir machen Absätze daraus.
        // 1) sehr viele Leerzeilen -> 2
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        // 2) In Absätze splitten
        $rawParts = preg_split('/\n\n+/u', $text) ?: [];

        $parts = [];
        foreach ($rawParts as $part) {
            $part = $this->normalizeText($part);
            if ($part === '') {
                continue;
            }

            // Häufig sind PDFs "zeilenweise"; sehr kurze Teile eher als "line noise" behandeln.
            if (!$this->isUsefulText($part) || $this->isLikelyUiJunk($part)) {
                continue;
            }

            // Sehr kurze Fragmente: nur behalten wenn Natural Language oder starker Keyword-Hit.
            if (mb_strlen($part) < 40
                && !ScormTextExtractionSupport::looksLikeNaturalLanguage($part)
                && !$this->containsStrongKeyword($part)
            ) {
                continue;
            }

            // "Nur Namen" ist i.d.R. kein Lerninhalt; Ausnahme wenn ein starkes Keyword enthalten ist.
            if (mb_strlen($part) < 80
                && $this->isLikelyOnlyNames($part)
                && !$this->containsStrongKeyword($part)
            ) {
                continue;
            }

            $parts[] = $part;
        }

        return $this->uniqueTexts($parts);
    }

    private function ensureUtf8(string $value): string
    {
        // pdfparser liefert i.d.R. UTF-8; bei Metadaten kann aber PDFDocEncoding vorkommen.
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return PDFDocEncoding::convertPDFDoc2UTF8($value);
    }

    private function normalizeText(string $text): string
    {
        return ScormTextExtractionSupport::normalizeText($text);
    }

    private function isUsefulText(string $text): bool
    {
        return ScormTextExtractionSupport::isUsefulText($text, $this->ignoredExactTexts);
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    private function filterTextPartsForPdf(array $texts): array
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
    private function buildPdfText(array $texts): string
    {
        return ScormTextExtractionSupport::buildParagraphText($texts);
    }
}
