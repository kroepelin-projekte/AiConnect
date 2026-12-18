<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Turns one COPage page XML document into the plain text that gets embedded.
 *
 * Deliberately free of ILIAS, of the database and of any configuration, so that it can be covered
 * by unit tests (see tests/Unit/PageXmlTextExtractorTest.php) - the same reasoning that keeps
 * AiConnect\Sparse\TrigramSparseVectorizer pure.
 *
 * ## Why a whitelist, and why not simply "all text"
 *
 * A page's XML holds more than its text. `<Plugged>` carries a page component plugin's stored
 * properties - element ids, timestamps - and `<PlaceHolder>`, `<Resources>` and the layout grid
 * carry none at all. Taking the document's textContent would index "1051" and
 * "2026-09-03 17:23:16" as if they were prose. So the walk descends through the structure and
 * emits text only where the DTD says there is text, never from an element it does not know.
 *
 * ## What counts as text
 *
 * `<Paragraph>` is the bulk of it and was, until milestone A4, the whole of it. The rest are the
 * places where a page keeps the words a reader sees but an author did not type into a paragraph:
 *
 * | Element | What it carries |
 * |---|---|
 * | `Paragraph` | the prose, with its heading characteristic |
 * | `TabCaption` | the heading of a tab or accordion pane - often the only structure on a page |
 * | `Caption` | a figure's caption and a table's caption |
 * | `TextRepresentation` | an image's alternative text |
 * | `Title` (of `Table`, of `FileList`) | what the table or the file list is called |
 * | `Location` (of `FileItem`) | the name of a file attached to the page |
 * | `ContentInclude` | a media pool snippet, resolved through the caller - see below |
 * | `PluggedProperty` | a page component plugin's stored values, where they read as text |
 *
 * Deliberately *not* read: `Identifier` and `Format` of a file item (an id and a MIME type),
 * `Summary` of a table (written for screen readers, and a duplicate of the caption in practice),
 * and the caption of a `MediaAliasItem` whose purpose is not `Standard`, which is the same caption
 * a second time. And a page component plugin's *rendered* output: `<Plugged>` gives up its
 * property bag and nothing else. Calling the plugin's own renderer would reach the rest, and is
 * not done here - this class touches no ILIAS, no database and no foreign code.
 *
 * ## Content includes
 *
 * `<ContentInclude ContentType="mep" ContentId="13"/>` is a media pool snippet, and its text lives
 * in a *different* `page_object` row. A page built from snippets therefore used to index as empty.
 * Resolving it needs the database, which this class must not touch, so the caller passes a
 * resolver: a callable that answers `(string $content_type, int $content_id)` with that row's raw
 * XML, or null. The walk then continues into it, one level deep (`MAX_INCLUDE_DEPTH`), with the
 * snippets already on the path remembered so that a snippet including itself cannot loop.
 *
 * ## Why the walk is recursive rather than a string cast
 *
 * `(string) $simplexml_paragraph` - what this code used to do - returns only the element's *direct*
 * text nodes. Every child element's text is dropped, and the DTD (%text; in ilias_pg_9.dtd) allows
 * thirteen of them inside a paragraph: Strong, Emph, Important, Accent, Keyw, Code, Quotation,
 * Comment, Footnote, Sub, Sup, Marked, Anchor, plus IntLink and ExtLink. So
 *
 *     <Paragraph>Hallo <Strong>Welt</Strong> und mehr</Paragraph>
 *
 * indexed as "Hallo  und mehr". Emphasised words and link labels are exactly the words a page is
 * about, which made this worse than the missing character count suggests.
 */
final class PageXmlTextExtractor
{
    /**
     * Paragraph characteristics that are rendered as a markdown heading, so that the structure of a
     * page survives into the chunk and the embedding.
     */
    private const array HEADINGS = [
        'Headline1' => '## ',
        'Headline2' => '### ',
        'Headline3' => '#### ',
    ];

    /**
     * How many levels of `<ContentInclude>` are followed.
     *
     * One. A snippet that is itself built from snippets is a media pool arrangement nobody has
     * been seen to make, and every extra level multiplies the queries a single page costs while
     * the text it can add keeps shrinking. The path guard below is what makes raising this safe,
     * not what makes one level safe - one level cannot loop.
     */
    private const int MAX_INCLUDE_DEPTH = 1;

    /**
     * Extracts the readable text of one page.
     *
     * @param string $xml the raw `page_object.content` column
     * @param callable|null $resolve_include answers `(string $content_type, int $content_id)` with
     *                                       the raw XML of that media pool snippet, or null when
     *                                       there is none. Null for the whole parameter means
     *                                       "do not resolve includes", which is what a caller
     *                                       without a database passes
     *
     * @return string|null the page's text, possibly empty when the page carries no text at all;
     *                     null when the XML could not be parsed. The two cases are kept apart on
     *                     purpose: an empty page is normal and silent, unparsable content is a
     *                     defect in exactly one page and the caller wants to name it in the log
     *                     rather than lose the whole object over it
     */
    public function extract(string $xml, ?callable $resolve_include = null): ?string
    {
        if (trim($xml) === '') {
            return '';
        }

        $document = $this->load($xml);
        if ($document === null) {
            return null;
        }

        $blocks = [];
        $this->collectBlocks($document->documentElement, $blocks, $resolve_include, [], 0);

        return implode("\n", $blocks);
    }

    /**
     * Parses page XML, or answers null.
     *
     * COPage content is not always well-formed - a hand-edited HTML source block or an entity the
     * page editor let through is enough. Without the internal error handling, libxml writes to
     * PHP's error stream and `loadXML()` still returns false, which the code that preceded this
     * then called a method on.
     *
     * No LIBXML_NOENT, ever: despite its name it *enables* entity substitution, external entities
     * included, and a `<!ENTITY x SYSTEM "file:///...">` would then put any file the cron user can
     * read into the index. ILIAS stores page XML without a DOCTYPE, so a page that carries one is
     * refused like unparsable XML - the predefined entities (`&amp;` and friends) need no DTD.
     */
    private function load(string $xml): ?DOMDocument
    {
        $document = new DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $document->documentElement === null || $document->doctype !== null) {
            return null;
        }

        return $document;
    }

    /**
     * Descends through a page's structure, emitting one block of text per element that has any.
     *
     * The shape is a whitelist and that is the whole safety property: an element this method does
     * not name contributes nothing itself, it is only descended into, and a text node is never
     * read except through `renderNode()` from an element that was named. So a new page component
     * in some future ILIAS version adds nothing to the index rather than adding its internals.
     *
     * A `Paragraph` is emitted and *not* descended into - `renderNode()` renders everything below
     * it, and descending as well would emit a nested paragraph twice.
     *
     * @param list<string>        $blocks  collected in document order
     * @param array<string, true> $visited the content includes on the path to here, against loops
     */
    private function collectBlocks(
        ?DOMNode $node,
        array &$blocks,
        ?callable $resolve_include,
        array $visited,
        int $depth,
    ): void {
        if ($node === null) {
            return;
        }

        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            switch ($child->nodeName) {
                case 'Paragraph':
                    $text = trim($this->renderNode($child));
                    if ($text !== '') {
                        $blocks[] = $this->headingPrefix($child) . $text;
                    }
                    break;

                case 'Tab':
                    // The caption of a tab is serialised *after* its content - the DTD says
                    // `Tab (PageContent*, TabCaption?)` - so it is pulled forward here rather
                    // than being emitted in document order, where it would read as the heading
                    // of the pane below it.
                    $caption = $this->firstChildNamed($child, 'TabCaption');
                    $text = $caption === null ? '' : trim($this->renderNode($caption));
                    if ($text !== '') {
                        $blocks[] = '### ' . $text;
                    }

                    $this->collectBlocks($child, $blocks, $resolve_include, $visited, $depth);
                    break;

                case 'TabCaption':
                    // Already emitted, by its own Tab above.
                    break;

                case 'MediaAliasItem':
                    // A media object carries one alias item per purpose, and the fullscreen and
                    // additional ones repeat the standard one's caption. Indexing all three would
                    // put the same sentence into the chunk three times.
                    if ($child->getAttribute('Purpose') === 'Standard') {
                        $this->collectBlocks($child, $blocks, $resolve_include, $visited, $depth);
                    }
                    break;

                case 'Caption':
                case 'TextRepresentation':
                    $text = trim($this->renderNode($child));
                    if ($text !== '') {
                        $blocks[] = $text;
                    }
                    break;

                case 'Title':
                    // `Title` is a generic element name; only these two parents make it a heading
                    // a reader sees.
                    if (\in_array($this->parentName($child), ['Table', 'FileList'], true)) {
                        $text = trim($this->renderNode($child));
                        if ($text !== '') {
                            $blocks[] = $text;
                        }
                    }
                    break;

                case 'Location':
                    // The file name of an attached file. Its siblings are an ILIAS id and a MIME
                    // type, which is why this is read by name rather than the file item as a whole.
                    if ($this->parentName($child) === 'FileItem') {
                        $text = trim($this->renderNode($child));
                        if ($text !== '') {
                            $blocks[] = '- ' . $text;
                        }
                    }
                    break;

                case 'ContentInclude':
                    $this->collectInclude($child, $blocks, $resolve_include, $visited, $depth);
                    break;

                case 'Plugged':
                    $this->collectPluggedProperties($child, $blocks);
                    break;

                default:
                    $this->collectBlocks($child, $blocks, $resolve_include, $visited, $depth);
            }
        }
    }

    /**
     * Resolves one media pool snippet and continues the walk inside it.
     *
     * Everything that can go wrong here means "this include contributes nothing": no resolver, the
     * depth limit, a malformed reference, a snippet that does not exist, one that is already on
     * the path, one whose own XML will not parse. None of them is worth failing a page over, and
     * the caller has no way to act on any of them.
     *
     * @param list<string>        $blocks
     * @param array<string, true> $visited
     */
    private function collectInclude(
        DOMElement $node,
        array &$blocks,
        ?callable $resolve_include,
        array $visited,
        int $depth,
    ): void {
        if ($resolve_include === null || $depth >= self::MAX_INCLUDE_DEPTH) {
            return;
        }

        $content_type = $node->getAttribute('ContentType');
        $content_id = (int) $node->getAttribute('ContentId');
        $key = $content_type . ':' . $content_id;

        if ($content_type === '' || $content_id <= 0 || isset($visited[$key])) {
            return;
        }

        $xml = $resolve_include($content_type, $content_id);
        if (!\is_string($xml) || trim($xml) === '') {
            return;
        }

        $document = $this->load($xml);
        if ($document === null) {
            return;
        }

        $visited[$key] = true;

        $this->collectBlocks($document->documentElement, $blocks, $resolve_include, $visited, $depth + 1);
    }

    /**
     * The property values of a page component plugin element that read as human text.
     *
     * A plugin keeps its data in one of two places. Either in this property bag, which is
     * serialised into the page XML - then the text is right here and costs a `trim()` to read.
     * Or in its own tables, with nothing but an id in the bag - then nothing short of running the
     * plugin's own renderer can reach it, which this class does not do and must not do.
     *
     * So this covers the first kind, and it covers it for every plugin at once, present and
     * future, without anybody implementing anything: a plugin that starts storing its headline as
     * a property is indexed from the next harvester run, and one that never does is exactly as
     * invisible as it was. The second kind stays out, deliberately: running a plugin's renderer in
     * the cron costs far more than the text is worth.
     *
     * There is a second, quieter benefit: a property lives in `page_object.content`, so editing it
     * moves the page's `last_change`, and the harvester's cheap source hash notices on its own. A
     * plugin's own table moves nothing the harvester can see.
     *
     * @param list<string> $blocks
     */
    private function collectPluggedProperties(DOMElement $plugged, array &$blocks): void
    {
        foreach ($plugged->getElementsByTagName('PluggedProperty') as $property) {
            $text = $this->humanText($property->textContent);

            if ($text !== '') {
                $blocks[] = $text;
            }
        }
    }

    /**
     * A property value if it reads as prose, the empty string if it reads as machinery.
     *
     * The bag is untyped - the same five properties can hold a headline, a record id, a serialised
     * array and a theme name - so what is text has to be decided from the value's shape. Deciding
     * it from the property *name* was the alternative and is worse: it would mean an allow list of
     * names to maintain for ever, and a plugin whose fields are called `t1` and `t2` would be
     * indexed as nothing while its author had every reason to expect otherwise.
     *
     * The rules, in the order they are cheapest to check. A value is **not** text when it
     *
     * - carries no letter at all - an id, a count, an epoch, a date like `2026-09-03 17:23:16`;
     * - is serialised PHP (`a:1:{i:0;s:2:"92";}`) or JSON - a structure, not a sentence;
     * - is a single token built out of machine separators - `not_set`, `il__file_4711`,
     *   `uxt_theme_dev#:#file-view`, a path, a URL, a class name;
     * - is a SCREAMING_SNAKE constant - `FILTER_NONE`, `CONTAINER_CURRENT_RECURSIVE`;
     * - is a hexadecimal digest or a UUID.
     *
     * What survives is everything with a letter in it that does not look like one of those, down
     * to a single word: a headline may well be one, and the cost of letting a stray `cards` or
     * `left` through is a word in a chunk, while the cost of dropping `Blindbacken` is the answer
     * to somebody's question.
     *
     * HTML is stripped, because a rich text field stored in a property arrives as markup.
     */
    private function humanText(string $value): string
    {
        $value = trim($value);

        if ($value === '' || !preg_match('/\p{L}/u', $value)) {
            return '';
        }

        // Serialised PHP or JSON: a structure that happens to contain words.
        if (preg_match('/^(?:[aOsibdN]:\d|[aN]:\{|[\[{])/', $value)) {
            return '';
        }

        // A digest or a UUID.
        if (preg_match('/^[0-9a-f]{32,}$/i', $value)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
            return '';
        }

        // A single token glued together out of machine separators. The whitespace test is what
        // keeps this from eating prose: "Der Teig ruht kühl" has spaces, "il__file_4711" has not.
        if (!preg_match('/\s/u', $value) && preg_match('~[_#/\\\\|:]~', $value)) {
            return '';
        }

        // A constant.
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $value)) {
            return '';
        }

        $text = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // Stripping markup can leave nothing behind, and an empty block must not be emitted.
        return preg_match('/\p{L}/u', $text) === 1 ? $text : '';
    }

    private function firstChildNamed(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === $name) {
                return $child;
            }
        }

        return null;
    }

    private function parentName(DOMElement $node): string
    {
        return $node->parentNode instanceof DOMElement ? $node->parentNode->nodeName : '';
    }

    private function headingPrefix(DOMElement $paragraph): string
    {
        return self::HEADINGS[$paragraph->getAttribute('Characteristic')] ?? '';
    }

    /**
     * Walks a paragraph and everything below it, emitting text.
     *
     * Inline elements contribute their text and nothing else - the point of the walk is that they
     * contribute it *at all*. Only the two elements that carry structure are treated specially:
     * `<br/>`, which is a line break, and `<SimpleListItem>`, which becomes a markdown bullet so
     * that a list still reads as a list once it is a chunk in a prompt.
     */
    private function renderNode(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->data;
        }

        if (!$node instanceof DOMElement) {
            return '';
        }

        if ($node->nodeName === 'br') {
            return "\n";
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->renderNode($child);
        }

        if ($node->nodeName === 'SimpleListItem') {
            $item = trim($text);

            return $item === '' ? '' : '- ' . $item . "\n";
        }

        if ($node->nodeName === 'SimpleBulletList' || $node->nodeName === 'SimpleNumberedList') {
            // A list sits inside a paragraph, between that paragraph's own text. Keeping it on its
            // own lines stops it running into the sentence before it.
            return "\n" . $text;
        }

        return $text;
    }
}
