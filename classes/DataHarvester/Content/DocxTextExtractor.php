<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use DOMDocument;
use DOMElement;
use DOMNode;
use ZipArchive;

/**
 * The readable text of a Word document (`.docx`).
 *
 * ## Why this can be done without a new dependency
 *
 * A `.docx` is a ZIP archive, and the document's body is one entry inside it: `word/document.xml`.
 * `ext-zip` and `ext-dom` are all it takes. The walk is the same shape as `PageXmlTextExtractor`:
 * take the text nodes, turn the structural elements into line breaks, and ignore everything else.
 *
 * ## What is read, and what is not
 *
 * Read: the body - paragraphs, runs, tables, and the heading styles, which become `##` markers so a
 * chunk from the middle of a long document still says which section it is in.
 *
 * Not read: headers, footers, footnotes, endnotes, comments and tracked-change metadata. They live
 * in their own entries (`word/header1.xml` and friends) and are mostly page furniture - a running
 * title on every page would be repeated into every chunk, which is exactly what the chunk context
 * transformer already does properly. A comment is somebody's aside about the text rather than the
 * text.
 *
 * Deleted text is skipped: a tracked deletion keeps its characters in `<w:delText>`, and indexing
 * those would put back exactly what an author took out.
 *
 * ## Return value
 *
 * `null` means "this is not a Word document, or it cannot be read" - the caller then falls through
 * to its other formats. An empty string means "this is a Word document with no text in it", which
 * is a different thing and must not send the caller looking further.
 */
final class DocxTextExtractor
{
    /** The single archive entry holding the document body. Its presence is what identifies a docx. */
    private const string BODY_ENTRY = 'word/document.xml';

    /**
     * The most XML this will decompress, in bytes.
     *
     * `max_file_size_mb` guards the file on disk, and a ZIP entry can expand to many times that -
     * so the archive gets its own limit, checked before a byte is read. 64 MB of WordprocessingML
     * is a document far longer than anything `max_content_chars` would keep anyway.
     */
    private const int MAX_UNCOMPRESSED_BYTES = 67108864;

    /** The WordprocessingML namespace. Everything structural in the body is in it. */
    private const string NS_WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function extract(string $path): ?string
    {
        $xml = $this->readBody($path);
        if ($xml === null) {
            return null;
        }

        $document = new DOMDocument();

        $previous = libxml_use_internal_errors(true);
        // The file comes from an upload, so the parser gets no flag that makes it fetch or expand
        // anything. LIBXML_NONET forbids network access. LIBXML_NOENT must never be added: despite
        // its name it *enables* entity substitution, external entities included, and with it a
        // `<!ENTITY x SYSTEM "file:///...">` in an uploaded document put any file the cron user
        // can read - the plugin's own .env among them - into the index as the document's text.
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            return null;
        }

        // Word never writes a DOCTYPE, so a document that has one was made by hand, and the only
        // thing a DTD could add here is entity declarations. Refused outright, as a second line
        // behind the missing flag. Checked on the parsed tree rather than by searching the string,
        // which a UTF-16 encoded body would slip past.
        if ($document->doctype !== null) {
            return null;
        }

        $body = $document->getElementsByTagNameNS(self::NS_WORD, 'body')->item(0);
        if (!$body instanceof DOMElement) {
            // A body-less document.xml is not a document we can read. Null rather than '' so the
            // caller keeps looking.
            return null;
        }

        $lines = [];
        foreach ($body->getElementsByTagNameNS(self::NS_WORD, 'p') as $paragraph) {
            $text = trim($this->renderParagraph($paragraph));
            if ($text === '') {
                continue;
            }

            $lines[] = $this->headingPrefix($paragraph) . $text;
        }

        return implode("\n", $lines);
    }

    /**
     * The body entry, or null when this is not a readable Word document.
     *
     * Note what is *not* used to decide: the file extension. The caller does not trust it either -
     * a `.docx` is identified by being a ZIP that contains the body entry, which is a fact about the
     * file rather than about its name.
     */
    private function readBody(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        // ext-zip has no polyfill, so unlike for intl the class check is a true test. ILIAS requires
        // the extension, but "a Word file gives no text" is a better failure than a fatal error in
        // the middle of a harvester run if somebody runs this with a PHP that lacks it.
        if (!class_exists(ZipArchive::class)) {
            return null;
        }

        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $stat = $archive->statName(self::BODY_ENTRY);
            if ($stat === false) {
                // A ZIP without this entry: an ordinary archive, or another Office format.
                return null;
            }

            if ((int) ($stat['size'] ?? 0) > self::MAX_UNCOMPRESSED_BYTES) {
                return null;
            }

            $xml = $archive->getFromName(self::BODY_ENTRY);

            return $xml === false || $xml === '' ? null : $xml;
        } finally {
            $archive->close();
        }
    }

    /**
     * One paragraph, as the text of its runs.
     *
     * Walked rather than taken from `textContent` for the same reason the page extractor walks: a
     * paragraph holds more than its text. `<w:delText>` is deleted text kept for track-changes, and
     * `<w:instrText>` is a field instruction such as a `HYPERLINK` code or a table-of-contents
     * switch - both are inside the paragraph and neither is anything a reader sees.
     */
    private function renderParagraph(DOMNode $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            if ($child->namespaceURI !== self::NS_WORD) {
                continue;
            }

            switch ($child->localName) {
                case 't':
                    $text .= $child->textContent;
                    break;

                case 'tab':
                    $text .= ' ';
                    break;

                case 'br':
                case 'cr':
                    $text .= "\n";
                    break;

                case 'delText':
                case 'instrText':
                    // Deleted text and field instructions are not what the document says.
                    break;

                case 'pPr':
                    // Paragraph properties - the style lives here, and headingPrefix() reads it.
                    break;

                default:
                    // A run, a hyperlink, a smart tag, a content control: containers whose text is
                    // one level further down.
                    $text .= $this->renderParagraph($child);
            }
        }

        return $text;
    }

    /**
     * `## ` for a heading paragraph, nested one level deeper per heading level, and '' otherwise.
     *
     * Word records the level in the style name - `Heading1`, `berschrift1` in a German template, and
     * whatever a custom template calls it. Matching on the trailing digit of a style whose name
     * starts with a known heading prefix covers the built-in templates in the languages this
     * installation sees; an unrecognised style simply yields no prefix, which costs a marker and
     * never mangles the text.
     */
    private function headingPrefix(DOMElement $paragraph): string
    {
        foreach ($paragraph->getElementsByTagNameNS(self::NS_WORD, 'pStyle') as $style) {
            $name = $style->getAttributeNS(self::NS_WORD, 'val');

            if (!preg_match('/^(?:heading|berschrift|titre|titolo|kop)\s*(\d)$/i', $name, $matches)) {
                continue;
            }

            $level = max(1, min(4, (int) $matches[1]));

            return str_repeat('#', $level + 1) . ' ';
        }

        return '';
    }
}
