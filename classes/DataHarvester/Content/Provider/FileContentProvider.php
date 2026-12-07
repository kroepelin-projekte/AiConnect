<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

final class FileContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'file';
    /**
     * - `v2`: the repository path folded into the hash
     * - `v3`: Word documents are extracted instead of skipped, so every file re-reads once
     */
    private const string SOURCE_HASH_VERSION = 'file-provider-v3';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $title = $obj->getTitle();
        $description = $obj->getDescription();
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        // Object specific content
        $file = $this->resolveFilePath($obj);
        if (is_file($file) && is_readable($file)) {
            if ($this->exceedsMaxFileSize($file)) {
                // Skip content extraction for oversized files (e.g. large PDFs) rather than
                // risking exhausting the memory limit on a single object - the Smalot PDF parser
                // in particular can use many times the file size while parsing. The object is
                // still indexed with its title/description below.
                $this->logger->warning(sprintf(
                    'AiConnect FileContentProvider: skipping content extraction for ref_id=%d, file exceeds max_file_size_mb (%d MB)',
                    $ref_id,
                    (int) $this->settings->get('max_file_size_mb', (string) Config::MAX_FILE_SIZE_MB_FALLBACK),
                ));
            } else {
                $extracted = $this->extractTextFromUnknownFile($file);
                if ($extracted !== null && $extracted !== '') {
                    $raw_content .= 'Inhalt: ' . $extracted;
                }
            }
        }

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $title,
            description: $description,
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }
    private function exceedsMaxFileSize(string $path): bool
    {
        $max_mb = (int) $this->settings->get('max_file_size_mb', (string) Config::MAX_FILE_SIZE_MB_FALLBACK);
        if ($max_mb <= 0) {
            // 0 (or misconfigured negative) means "no limit".
            return false;
        }

        $size = @filesize($path);
        if ($size === false) {
            return false;
        }

        return $size > $max_mb * 1024 * 1024;
    }

    private function extractTextFromUnknownFile(string $path): ?string
    {
        // We don't trust the file extension (it may have none), so we try to *detect* the type
        // and extract text accordingly.

        // 1) Magic-bytes check: read the first few bytes of the file.
        // PDFs typically start with the ASCII signature "%PDF-".
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            // File can't be opened (missing permissions, not found, etc.)
            return null;
        }

        $header = (string) fread($fh, 8);
        fclose($fh);

        $looksLikePdf = str_starts_with($header, '%PDF-');

        // "PK\x03\x04" is the ZIP local file header, and a .docx is a ZIP. The extractor answers
        // null for an archive that is not a Word document, so an ordinary .zip falls through to the
        // checks below and is refused there for containing NUL bytes - which is what we want for a
        // binary: findable by name, content left alone.
        if (str_starts_with($header, "PK\x03\x04")) {
            $text = (new DocxTextExtractor())->extract($path);
            if ($text !== null) {
                return $text !== '' ? $text : null;
            }
        }

        // 2) MIME type check (optional): ask the OS/PHP fileinfo extension what it thinks the file is.
        // This can catch cases where the PDF header isn't at byte 0, or where the magic-bytes read is too short.
        $isPdfMime = false;
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $mime = finfo_file($fi, $path);
                finfo_close($fi);
                $isPdfMime = ($mime === 'application/pdf');
            }
        }

        // If it looks like a PDF by signature or MIME, try to extract text using the PDF parser library.
        if ($looksLikePdf || $isPdfMime) {
            $text = $this->extractPdfTextWithSmalot($path);

            // Return null if we couldn't extract any useful text.
            // (This also happens for scanned/image-only PDFs without OCR.)
            return $text !== '' ? $text : null;
        }

        // Fallback: treat it like a plain text file and read its contents.
        // (We keep this conservative because the file could be binary.)
        $content = @file_get_contents($path);
        if ($content === false) {
            return null;
        }

        // Heuristic: if the first chunk contains NUL bytes, it's very likely a binary file,
        // so we don't return it as "text".
        if (str_contains(substr($content, 0, 4096), "\0")) {
            return null;
        }

        return $content;
    }

    private function extractPdfTextWithSmalot(string $path): string
    {
        // Parse a PDF and extract text using the Smalot PDF Parser library.
        try {
            $parser = new \Smalot\PdfParser\Parser([], Config::buildPdfParserConfig());
            $pdf = $parser->parseFile($path);

            // Extract all text content the library can find.
            $text = $pdf->getText();

            // Small normalization: remove trailing spaces/tabs before newlines to keep output cleaner.
            $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;

            return trim($text);
        } catch (\Throwable) {
            return '';
        }
    }

    private function resolveFilePath(\ilObject $obj): ?string
    {
        if (!method_exists($obj, 'getDirectory')) {
            return null;
        }

        return $obj->getDirectory() . '/data';
    }

    public function getSourceHash(int $ref_id): ?string
    {
        $obj = $this->getObject($ref_id);
        $file = $this->resolveFilePath($obj);

        // The path is part of the hash for the same reason it is part of the content hash: moving
        // a file to another course changes what the index says about it without changing a byte of
        // the file. Without this the precomputed hash would short-circuit load() and the payload
        // would keep the old location forever.
        [$path] = $this->getRepositoryPath($ref_id);

        if ($file === null || !is_file($file) || !is_readable($file)) {
            return $this->hashValues(
                self::SOURCE_HASH_VERSION,
                static::CONTENT_VERSION,
                $this->offlineMarker($ref_id),
                (string) $ref_id,
                (string) $obj->getTitle(),
                (string) $obj->getDescription(),
                $path,
                'missing-file',
            );
        }

        $size = filesize($file);
        $mtime = filemtime($file);

        $roles_with_read_access = $this->getRolesWithReadAccess($ref_id);
        if (empty($roles_with_read_access)) {
            $roles = '';
        } else {
            $roles = implode(', ', $roles_with_read_access);
        }

        return $this->hashValues(
            self::SOURCE_HASH_VERSION,
            static::CONTENT_VERSION,
            $this->offlineMarker($ref_id),
            (string) $ref_id,
            (string) $obj->getTitle(),
            (string) $obj->getDescription(),
            (string) ($size !== false ? $size : 'unknown-size'),
            (string) ($mtime !== false ? $mtime : 'unknown-mtime'),
            (string) $roles,
            $path,
        );
    }
}
