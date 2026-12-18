<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\PageXmlTextExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a COPage page contributes to the index, tested without ILIAS and without a database.
 *
 * The case that matters most is the first one: the extractor this replaced read a paragraph with
 * `(string) $simplexml_element`, which returns only the element's direct text nodes and silently
 * dropped every emphasised word and every link label. The rest of the tests are there so that the
 * fix cannot regress into "index the whole document", which would pull a page component plugin's
 * stored ids and timestamps in as if they were prose.
 */
final class PageXmlTextExtractorTest extends TestCase
{
    private PageXmlTextExtractor $extractor;

    protected function setUp(): void
    {
        $this->extractor = new PageXmlTextExtractor();
    }

    private function page(string $body): string
    {
        return '<PageObject><PageContent PCID="a">' . $body . '</PageContent></PageObject>';
    }

    public function testTextInsideInlineElementsIsKept(): void
    {
        $xml = $this->page('<Paragraph>Hallo <Strong>Welt</Strong> und mehr</Paragraph>');

        self::assertSame('Hallo Welt und mehr', $this->extractor->extract($xml));
    }

    public function testEveryInlineElementTheDtdAllowsContributesItsText(): void
    {
        $xml = $this->page(
            '<Paragraph>'
            . '<Emph>eins</Emph> <Strong>zwei</Strong> <Important>drei</Important> '
            . '<Accent>vier</Accent> <Keyw>fuenf</Keyw> <Code>sechs</Code> '
            . '<Quotation>sieben</Quotation> <Comment>acht</Comment> <Footnote>neun</Footnote> '
            . '<Sub>zehn</Sub> <Sup>elf</Sup> <Marked Class="x">zwoelf</Marked> '
            . '<Anchor Name="a">dreizehn</Anchor> '
            . '<IntLink Target="il__pg_1" Type="PageObject">vierzehn</IntLink> '
            . '<ExtLink Href="https://example.org">fuenfzehn</ExtLink>'
            . '</Paragraph>',
        );

        $text = $this->extractor->extract($xml);

        foreach (['eins', 'zwei', 'drei', 'vier', 'fuenf', 'sechs', 'sieben', 'acht', 'neun',
            'zehn', 'elf', 'zwoelf', 'dreizehn', 'vierzehn', 'fuenfzehn'] as $word) {
            self::assertStringContainsString($word, (string) $text);
        }
    }

    public function testNestedInlineElementsAreFlattened(): void
    {
        $xml = $this->page('<Paragraph>a <Strong>b <Emph>c</Emph> d</Strong> e</Paragraph>');

        self::assertSame('a b c d e', $this->extractor->extract($xml));
    }

    public function testHeadlineCharacteristicsBecomeMarkdownHeadings(): void
    {
        $xml = $this->page(
            '<Paragraph Characteristic="Headline1">Erstens</Paragraph>'
            . '<Paragraph Characteristic="Headline2">Zweitens</Paragraph>'
            . '<Paragraph Characteristic="Headline3">Drittens</Paragraph>'
            . '<Paragraph Characteristic="Standard">Fliesstext</Paragraph>',
        );

        self::assertSame(
            "## Erstens\n### Zweitens\n#### Drittens\nFliesstext",
            $this->extractor->extract($xml),
        );
    }

    public function testLineBreaksBecomeNewlines(): void
    {
        $xml = $this->page('<Paragraph>oben<br/>unten</Paragraph>');

        self::assertSame("oben\nunten", $this->extractor->extract($xml));
    }

    public function testListItemsBecomeBulletsAndKeepTheirInlineText(): void
    {
        $xml = $this->page(
            '<Paragraph>Zutaten:'
            . '<SimpleBulletList>'
            . '<SimpleListItem>Mehl</SimpleListItem>'
            . '<SimpleListItem><Strong>Zucker</Strong></SimpleListItem>'
            . '</SimpleBulletList>'
            . '</Paragraph>',
        );

        self::assertSame("Zutaten:\n- Mehl\n- Zucker", $this->extractor->extract($xml));
    }

    public function testParagraphsInTableCellsAreExtractedOnce(): void
    {
        $xml = $this->page(
            '<Table><TableRow>'
            . '<TableData><PageContent PCID="b"><Paragraph>Zelle</Paragraph></PageContent></TableData>'
            . '</TableRow></Table>',
        );

        self::assertSame('Zelle', $this->extractor->extract($xml));
    }

    public function testStoredPluginPropertiesAreNotTreatedAsText(): void
    {
        // A real page from this installation: the whole body is a page component plugin, whose
        // stored properties are ids and timestamps. Indexing them would be worse than indexing
        // nothing, because they embed as if they meant something.
        $xml = $this->page(
            '<Plugged PluginName="AiConnectPageContent" PluginVersion="0.19.0">'
            . '<PluggedProperty Name="element_id">2696</PluggedProperty>'
            . '<PluggedProperty Name="updated_at">2026-09-03 22:02:30</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame('', $this->extractor->extract($xml));
    }

    public function testLayoutOnlyContentYieldsNothing(): void
    {
        $xml = $this->page('<Resources><ResourceList Type="cat"/></Resources>');

        self::assertSame('', $this->extractor->extract($xml));
    }

    public function testEmptyPageYieldsEmptyString(): void
    {
        self::assertSame('', $this->extractor->extract('<PageObject></PageObject>'));
        self::assertSame('', $this->extractor->extract(''));
    }

    public function testMalformedXmlIsReportedAsNullRatherThanCrashing(): void
    {
        self::assertNull($this->extractor->extract('<PageObject><Paragraph>offen</PageObject>'));
    }

    public function testAnExternalEntityDoesNotReadAFileFromTheServer(): void
    {
        $marker = tempnam(sys_get_temp_dir(), 'aiconnect-page-');
        file_put_contents($marker, 'AICONNECT-XXE-MARKER');

        try {
            $result = $this->extractor->extract(
                '<!DOCTYPE PageObject [<!ENTITY x SYSTEM "file://' . $marker . '">]>'
                . $this->page('<Paragraph>&x;</Paragraph>'),
            );
        } finally {
            @unlink($marker);
        }

        self::assertNull($result);
    }

    public function testAPageWithAnInternalDtdIsRefused(): void
    {
        // ILIAS stores page XML without a DOCTYPE; one in page_object.content was put there by
        // something other than the page editor.
        self::assertNull($this->extractor->extract(
            '<!DOCTYPE PageObject [<!ENTITY x "eingeschleust">]>'
            . $this->page('<Paragraph>&x;</Paragraph>'),
        ));
    }

    public function testEmptyParagraphsAreSkipped(): void
    {
        $xml = $this->page('<Paragraph></Paragraph><Paragraph>  </Paragraph><Paragraph>da</Paragraph>');

        self::assertSame('da', $this->extractor->extract($xml));
    }

    public function testEntitiesAreDecoded(): void
    {
        $xml = $this->page('<Paragraph>Bier &amp; Brezn &lt;3</Paragraph>');

        self::assertSame('Bier & Brezn <3', $this->extractor->extract($xml));
    }

    // --- plan A4: the text that is not in a paragraph --------------------------------------

    public function testTabCaptionsAreEmittedAsHeadingsAboveTheirContent(): void
    {
        // The DTD serialises Tab as (PageContent*, TabCaption?), so the caption comes *after* the
        // content in the document - reading it in document order would print each heading under
        // the pane it belongs to.
        $xml = $this->page(
            '<Tabs Type="HorizontalAccordion">'
            . '<Tab PCID="t1"><PageContent PCID="c1"><Paragraph>Inhalt eins</Paragraph></PageContent>'
            . '<TabCaption>Erster Reiter</TabCaption></Tab>'
            . '<Tab PCID="t2"><PageContent PCID="c2"><Paragraph>Inhalt zwei</Paragraph></PageContent>'
            . '<TabCaption>Zweiter Reiter</TabCaption></Tab>'
            . '</Tabs>',
        );

        self::assertSame(
            "### Erster Reiter\nInhalt eins\n### Zweiter Reiter\nInhalt zwei",
            $this->extractor->extract($xml),
        );
    }

    public function testTableTitleAndCaptionAreIndexedAlongsideTheCells(): void
    {
        $xml = $this->page(
            '<Table Language="de"><Title>Backzeiten</Title><Caption Align="bottom">Werte bei '
            . '180 Grad</Caption><Summary>Nur fuer Screenreader</Summary>'
            . '<TableRow><TableData><PageContent PCID="z"><Paragraph>Biskuit</Paragraph>'
            . '</PageContent></TableData></TableRow></Table>',
        );

        $text = (string) $this->extractor->extract($xml);

        self::assertStringContainsString('Backzeiten', $text);
        self::assertStringContainsString('Werte bei 180 Grad', $text);
        self::assertStringContainsString('Biskuit', $text);
        self::assertStringNotContainsString('Screenreader', $text);
    }

    public function testFileListContributesItsTitleAndTheFileNamesButNotTheIds(): void
    {
        $xml = $this->page(
            '<FileList><Title>Vorlagen</Title>'
            . '<FileItem><Identifier Catalog="ILIAS" Entry="il__file_4711"/>'
            . '<Location Type="LocalFile">Rezept.pdf</Location>'
            . '<Format>application/pdf</Format></FileItem></FileList>',
        );

        $text = (string) $this->extractor->extract($xml);

        self::assertStringContainsString('Vorlagen', $text);
        self::assertStringContainsString('- Rezept.pdf', $text);
        self::assertStringNotContainsString('il__file_4711', $text);
        self::assertStringNotContainsString('application/pdf', $text);
    }

    public function testFigureCaptionAndAlternativeTextAreIndexedOnce(): void
    {
        $xml = $this->page(
            '<MediaObject><MediaAlias OriginId="il__mob_9"/>'
            . '<MediaAliasItem Purpose="Standard"><Caption Align="bottom">Teig nach dem Gehen'
            . '</Caption><TextRepresentation>Eine Schuessel mit Hefeteig</TextRepresentation>'
            . '</MediaAliasItem>'
            . '<MediaAliasItem Purpose="Fullscreen"><Caption Align="bottom">Teig nach dem Gehen'
            . '</Caption></MediaAliasItem></MediaObject>',
        );

        $text = (string) $this->extractor->extract($xml);

        self::assertSame(1, substr_count($text, 'Teig nach dem Gehen'));
        self::assertStringContainsString('Eine Schuessel mit Hefeteig', $text);
    }

    public function testAContentIncludeIsResolvedThroughTheCaller(): void
    {
        $xml = $this->page('<ContentInclude ContentType="mep" ContentId="13"/>');

        $text = $this->extractor->extract(
            $xml,
            static fn(string $type, int $id): ?string => $type === 'mep' && $id === 13
                ? '<PageObject><PageContent PCID="s"><Paragraph>Text aus dem Schnipsel</Paragraph></PageContent></PageObject>'
                : null,
        );

        self::assertSame('Text aus dem Schnipsel', $text);
    }

    public function testAContentIncludeContributesNothingWithoutAResolver(): void
    {
        $xml = $this->page('<ContentInclude ContentType="mep" ContentId="13"/>');

        self::assertSame('', $this->extractor->extract($xml));
    }

    public function testAnUnresolvableOrBrokenContentIncludeIsSkippedSilently(): void
    {
        $xml = $this->page(
            '<Paragraph>davor</Paragraph>'
            . '<ContentInclude ContentType="mep" ContentId="1"/>'
            . '<ContentInclude ContentType="mep" ContentId="2"/>'
            . '<ContentInclude ContentType="qpl" ContentId="3"/>'
            . '<Paragraph>danach</Paragraph>',
        );

        $text = $this->extractor->extract(
            $xml,
            static fn(string $type, int $id): ?string => match ($id) {
                1 => null,                                  // no such snippet
                2 => '<PageObject><Paragraph>offen',        // a snippet whose own XML is broken
                default => 'nie gefragt',
            },
        );

        self::assertSame("davor\ndanach", $text);
    }

    public function testASnippetThatIncludesItselfCannotLoop(): void
    {
        $snippet = '<PageObject><PageContent PCID="s"><Paragraph>Schnipsel</Paragraph>'
            . '<ContentInclude ContentType="mep" ContentId="13"/></PageContent></PageObject>';

        $text = $this->extractor->extract(
            $this->page('<ContentInclude ContentType="mep" ContentId="13"/>'),
            static fn(string $type, int $id): ?string => $snippet,
        );

        self::assertSame('Schnipsel', $text);
    }

    public function testAPageComponentPluginsIdsAndTimestampsAreStillNotIndexed(): void
    {
        // Eight of this installation's eleven content pages consist of nothing but this, and
        // neither the element id nor the timestamp is prose. The plugin's *text* lives in its own
        // tables and is out of reach without running its renderer, which this class does not do.
        $xml = $this->page(
            '<Plugged PluginName="AiConnectPageContent" PluginVersion="0.19.0">'
            . '<PluggedProperty Name="element_id">2696</PluggedProperty>'
            . '<PluggedProperty Name="updated_at">2026-09-03 22:02:30</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame('', $this->extractor->extract($xml));
    }

    public function testAPageComponentPluginsTextPropertiesAreIndexed(): void
    {
        // The case this exists for: a plugin that keeps its text in the property bag instead of
        // its own tables is indexed without implementing anything, now and in the future.
        $xml = $this->page(
            '<Plugged PluginName="UxTemplates" PluginVersion="2.1.0">'
            . '<PluggedProperty Name="collection_id">1</PluggedProperty>'
            . '<PluggedProperty Name="text_1">Willkommen in der Backstube</PluggedProperty>'
            . '<PluggedProperty Name="text_3">Hier lernst du das Blindbacken.</PluggedProperty>'
            . '<PluggedProperty Name="timestamp">1787131802</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame(
            "Willkommen in der Backstube\nHier lernst du das Blindbacken.",
            $this->extractor->extract($xml),
        );
    }

    #[DataProvider('machineValues')]
    public function testValuesThatAreMachineryAreNotIndexed(string $value): void
    {
        $xml = $this->page(
            '<Plugged PluginName="X" PluginVersion="1.0">'
            . '<PluggedProperty Name="whatever">' . htmlspecialchars($value, ENT_XML1) . '</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame('', $this->extractor->extract($xml), $value);
    }

    /** @return iterable<string, array{string}> */
    public static function machineValues(): iterable
    {
        yield 'a record id' => ['2696'];
        yield 'an epoch' => ['1787131802'];
        yield 'a timestamp' => ['2026-09-03 22:02:30'];
        yield 'a version' => ['0.19.0'];
        yield 'serialised php' => ['a:1:{i:0;s:2:"92";}'];
        yield 'json' => ['{"mode":"cards"}'];
        yield 'an ilias id' => ['il__file_4711'];
        yield 'a theme name' => ['uxt_theme_dev#:#file-view'];
        yield 'a flag' => ['not_set'];
        yield 'a constant' => ['CONTAINER_CURRENT_RECURSIVE'];
        yield 'a digest' => ['d41d8cd98f00b204e9800998ecf8427e'];
        yield 'a url' => ['https://example.org/vorlage'];
        yield 'markup with no text' => ['<br/><span class="x"></span>'];
        yield 'nothing at all' => ['   '];
    }

    public function testMarkupInAPropertyIsStripped(): void
    {
        $xml = $this->page(
            '<Plugged PluginName="X" PluginVersion="1.0">'
            . '<PluggedProperty Name="body">&lt;p&gt;Teig &lt;b&gt;kalt&lt;/b&gt; stellen&lt;/p&gt;</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame('Teig kalt stellen', $this->extractor->extract($xml));
    }

    public function testASingleWordPropertyIsKept(): void
    {
        // Deliberate: a headline can be one word, and dropping "Blindbacken" costs more than
        // letting a stray "cards" through.
        $xml = $this->page(
            '<Plugged PluginName="X" PluginVersion="1.0">'
            . '<PluggedProperty Name="head">Blindbacken</PluggedProperty>'
            . '</Plugged>',
        );

        self::assertSame('Blindbacken', $this->extractor->extract($xml));
    }
}
