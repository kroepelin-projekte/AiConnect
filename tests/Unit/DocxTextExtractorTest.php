<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\DocxTextExtractor;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The text of a Word document.
 *
 * The fixtures are built here rather than checked in as binary files: a `.docx` is a ZIP with one
 * XML entry, so writing it in the test keeps every case readable and lets each one show exactly the
 * markup it is about. This touches the filesystem and `ext-zip`, but no ILIAS and no database, so
 * it stays a unit test by the rule in phpunit.xml.
 */
final class DocxTextExtractorTest extends TestCase
{
    private DocxTextExtractor $extractor;

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        $this->extractor = new DocxTextExtractor();
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }

        $this->written = [];
    }

    public function testParagraphsBecomeLines(): void
    {
        $docx = $this->docx(
            $this->paragraph('Der Teig wird ungesuesst angeruehrt.')
            . $this->paragraph('Danach kommt er in den Ofen.'),
        );

        $this->assertSame(
            "Der Teig wird ungesuesst angeruehrt.\nDanach kommt er in den Ofen.",
            $this->extractor->extract($docx),
        );
    }

    public function testTextSplitAcrossRunsIsJoinedWithoutGaps(): void
    {
        // The case that makes a naive extractor look broken: Word splits a sentence into runs at
        // every formatting change, so a single bold word becomes three runs.
        $docx = $this->docx(
            '<w:p><w:r><w:t xml:space="preserve">Der Teig wird </w:t></w:r>'
            . '<w:r><w:rPr><w:b/></w:rPr><w:t>ungesuesst</w:t></w:r>'
            . '<w:r><w:t xml:space="preserve"> angeruehrt.</w:t></w:r></w:p>',
        );

        $this->assertSame('Der Teig wird ungesuesst angeruehrt.', $this->extractor->extract($docx));
    }

    public function testHeadingsBecomeMarkdownMarkers(): void
    {
        $docx = $this->docx(
            $this->paragraph('Rhabarberkuchen', 'Heading1')
            . $this->paragraph('Zutaten', 'Heading2')
            . $this->paragraph('500 g Rhabarber'),
        );

        $this->assertSame(
            "## Rhabarberkuchen\n### Zutaten\n500 g Rhabarber",
            $this->extractor->extract($docx),
        );
    }

    public function testAGermanTemplatesHeadingStyleIsRecognised(): void
    {
        $docx = $this->docx($this->paragraph('Zutaten', 'berschrift2'));

        $this->assertSame('### Zutaten', $this->extractor->extract($docx));
    }

    public function testAnUnknownParagraphStyleIsNotAHeadingAndKeepsItsText(): void
    {
        $docx = $this->docx($this->paragraph('Ein Zitat', 'IntenseQuote'));

        $this->assertSame('Ein Zitat', $this->extractor->extract($docx));
    }

    public function testLineBreaksAndTabsInsideAParagraph(): void
    {
        $docx = $this->docx(
            '<w:p><w:r><w:t>Erste Zeile</w:t><w:br/><w:t>Zweite Zeile</w:t>'
            . '<w:tab/><w:t>nach Tabulator</w:t></w:r></w:p>',
        );

        $this->assertSame(
            "Erste Zeile\nZweite Zeile nach Tabulator",
            $this->extractor->extract($docx),
        );
    }

    public function testDeletedTextIsNotExtracted(): void
    {
        // A tracked deletion keeps its characters in the file. Indexing them would put back exactly
        // what the author removed - and would do it invisibly, since the document does not show it.
        $docx = $this->docx(
            '<w:p><w:r><w:t xml:space="preserve">Der Teig wird </w:t></w:r>'
            . '<w:del><w:r><w:delText>auf keinen Fall </w:delText></w:r></w:del>'
            . '<w:r><w:t>kalt gestellt.</w:t></w:r></w:p>',
        );

        $text = $this->extractor->extract($docx);

        $this->assertSame('Der Teig wird kalt gestellt.', $text);
        $this->assertStringNotContainsString('auf keinen Fall', (string) $text);
    }

    public function testFieldInstructionsAreNotExtracted(): void
    {
        $docx = $this->docx(
            '<w:p><w:r><w:instrText> HYPERLINK "https://example.org/geheim" </w:instrText></w:r>'
            . '<w:r><w:t>Zur Beschreibung</w:t></w:r></w:p>',
        );

        $text = $this->extractor->extract($docx);

        $this->assertSame('Zur Beschreibung', $text);
        $this->assertStringNotContainsString('HYPERLINK', (string) $text);
    }

    public function testTableCellsContributeTheirText(): void
    {
        $docx = $this->docx(
            '<w:tbl><w:tr>'
            . '<w:tc>' . $this->paragraph('Zutat') . '</w:tc>'
            . '<w:tc>' . $this->paragraph('Menge') . '</w:tc>'
            . '</w:tr></w:tbl>',
        );

        $this->assertSame("Zutat\nMenge", $this->extractor->extract($docx));
    }

    public function testHyperlinkTextIsKept(): void
    {
        $docx = $this->docx(
            '<w:p><w:hyperlink r:id="rId5"><w:r><w:t>Baiserhaube</w:t></w:r></w:hyperlink></w:p>',
        );

        $this->assertSame('Baiserhaube', $this->extractor->extract($docx));
    }

    public function testEmptyParagraphsAreDropped(): void
    {
        $docx = $this->docx(
            $this->paragraph('Erste Zeile')
            . '<w:p/>'
            . '<w:p><w:r><w:t>   </w:t></w:r></w:p>'
            . $this->paragraph('Letzte Zeile'),
        );

        $this->assertSame("Erste Zeile\nLetzte Zeile", $this->extractor->extract($docx));
    }

    public function testADocumentWithNoTextIsAnEmptyStringNotNull(): void
    {
        // '' and null mean different things to the caller: '' is "a Word document that says
        // nothing", null is "not a Word document, keep looking".
        $this->assertSame('', $this->extractor->extract($this->docx('<w:p/>')));
    }

    public function testAZipThatIsNotAWordDocumentIsNull(): void
    {
        $path = $this->tempPath();
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('notizen.txt', 'irgendein Archiv');
        $archive->close();

        $this->assertNull($this->extractor->extract($path));
    }

    public function testAFileThatIsNotAZipIsNull(): void
    {
        $path = $this->tempPath();
        file_put_contents($path, 'Das ist einfach nur Text.');
        $this->written[] = $path;

        $this->assertNull($this->extractor->extract($path));
    }

    public function testAMissingFileIsNull(): void
    {
        $this->assertNull($this->extractor->extract('/nonexistent/does-not-exist.docx'));
    }

    public function testMalformedBodyXmlIsNull(): void
    {
        $path = $this->tempPath();
        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('word/document.xml', '<w:document><w:body><w:p>kaputt');
        $archive->close();

        $this->assertNull($this->extractor->extract($path));
    }

    // --- uploaded files are hostile: no entity may reach outside the document ----------------

    public function testAnExternalEntityDoesNotReadAFileFromTheServer(): void
    {
        // The reported attack: an uploaded docx whose body names a server file as an external
        // entity. The cron job used to substitute it and index the file - the .env with the API
        // keys was the obvious target.
        $marker = $this->tempPath();
        file_put_contents($marker, 'AICONNECT-XXE-MARKER');

        $result = $this->extractor->extract($this->rawDocx(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<!DOCTYPE w:document [<!ENTITY x SYSTEM "file://' . $marker . '">]>'
            . $this->documentWith('<w:p><w:r><w:t>&x;</w:t></w:r></w:p>'),
        ));

        $this->assertNull($result);
    }

    public function testADocumentWithAnInternalDtdIsRefused(): void
    {
        // Word never writes a DOCTYPE, so one is refused before anything is read - an internal
        // entity included, which is the shape of the exponential "billion laughs" expansion.
        $result = $this->extractor->extract($this->rawDocx(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<!DOCTYPE w:document [<!ENTITY x "eingeschleust">]>'
            . $this->documentWith('<w:p><w:r><w:t>&x;</w:t></w:r></w:p>'),
        ));

        $this->assertNull($result);
    }

    public function testADoctypeHiddenInUtf16IsRefusedToo(): void
    {
        // A byte search for "<!DOCTYPE" would miss this; the check on the parsed tree does not.
        $marker = $this->tempPath();
        file_put_contents($marker, 'AICONNECT-XXE-MARKER');

        $xml = '<?xml version="1.0" encoding="UTF-16"?>'
            . '<!DOCTYPE w:document [<!ENTITY x SYSTEM "file://' . $marker . '">]>'
            . $this->documentWith('<w:p><w:r><w:t>&x;</w:t></w:r></w:p>');

        $result = $this->extractor->extract(
            $this->rawDocx("\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8')),
        );

        $this->assertNull($result);
    }

    public function testPredefinedEntitiesStillWork(): void
    {
        $this->assertSame(
            'Bier & Brezn <3',
            $this->extractor->extract($this->docx('<w:p><w:r><w:t>Bier &amp; Brezn &lt;3</w:t></w:r></w:p>')),
        );
    }

    private function documentWith(string $body): string
    {
        return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . $body . '</w:body></w:document>';
    }

    /**
     * A .docx whose word/document.xml is exactly $xml, prolog and all.
     */
    private function rawDocx(string $xml): string
    {
        $path = $this->tempPath();

        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('[Content_Types].xml', '<Types/>');
        $archive->addFromString('word/document.xml', $xml);
        $archive->close();

        return $path;
    }

    private function paragraph(string $text, ?string $style = null): string
    {
        $properties = $style === null ? '' : '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>';

        return '<w:p>' . $properties . '<w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p>';
    }

    /**
     * Writes a minimal but structurally real .docx and returns its path.
     */
    private function docx(string $body): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . $body . '</w:body></w:document>';

        $path = $this->tempPath();

        $archive = new ZipArchive();
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('[Content_Types].xml', '<Types/>');
        $archive->addFromString('word/document.xml', $xml);
        $archive->close();

        return $path;
    }

    private function tempPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'aiconnect-docx-') . '.docx';
        $this->written[] = $path;

        return $path;
    }
}
