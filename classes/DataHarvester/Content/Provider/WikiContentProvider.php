<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A wiki: one document for the wiki itself, and one for each of its pages.
 *
 * ## The shape of the data
 *
 * `il_wiki_data` carries the wiki's own settings, of which only the introduction is text worth
 * indexing. The pages live in `il_wiki_page` (id, title, wiki_id, lang) and their content in
 * `page_object` under the parent type `wpg`, keyed by the page id.
 *
 * ## One document per page, plus one for the wiki itself
 *
 * A wiki page has no `ref_id`, so for a long time a wiki was a single document: a search returned
 * it once, the link pointed at the wiki rather than at the page that matched, and everything past
 * `max_content_chars` was silently not indexed at all. Measured on a three-hundred-page fixture,
 * that was twenty-eight pages - the alphabetical tail, because pages are ordered by title - and a
 * query for a word from one of them still returned the wiki, convincingly, from a chunk that did
 * not contain it.
 *
 * Since Part D each page is its own document with its own `sub_id`, `sub_title` and deep link, and
 * the wiki itself is one more, carrying its title, description and introduction. The cap now
 * applies per page and cuts nothing, a chunk can no longer straddle two pages, and editing one page
 * re-embeds one page.
 */
final class WikiContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'wiki';

    /** The COPage parent type a wiki's pages are stored under. */
    private const string PAGE_PARENT_TYPE = 'wpg';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The wiki itself: what it is called, what it is for, and its introduction.
     *
     * Its pages are **not** here any more; they are documents of their own. Without this document a
     * search for the wiki's own name would have nothing to match but a page that happens to mention
     * it.
     */
    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        $introduction = $this->getIntroduction($ref_id);
        if ($introduction !== '') {
            $raw_content .= "Einleitung: {$introduction}\n";
        }

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $obj->getTitle(),
            description: $obj->getDescription(),
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    /**
     * The wiki, then one document per page.
     *
     * A generator, and that matters here more than anywhere else: a three-hundred-page wiki was the
     * object that made `max_content_chars` necessary in the first place, and yielding page by page
     * is what keeps its whole text from having to be in memory at once.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $wiki_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);

        foreach ($this->pageRows($ref_id) as $row) {
            $page_id = (int) $row['page_id'];
            $page_title = trim((string) ($row['title'] ?? ''));
            $text = $this->extractPageText((string) $row['content'], $page_id, self::PAGE_PARENT_TYPE);

            if ($page_title === '' && $text === '') {
                continue;
            }

            // An empty page still contributes its title: in a wiki a page that exists at all is a
            // statement that the term exists, and somebody searching for it should find it.
            $heading = $page_title === '' ? '' : '## ' . $page_title . "\n";

            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: $type,
                url: $url,
                // The object title stays the object's, so a result list can say which wiki this
                // came from; the page's own name is the sub title.
                title: $wiki_title,
                description: $obj->getDescription(),
                raw_text: $this->initObjectContent($obj, $page_title === '' ? null : $page_title)
                    . 'Content: ' . $heading . $text . "\n",
                metadata: [
                    'ref_id' => $ref_id,
                    'type' => $type,
                ],
                sub_id: (string) $page_id,
                sub_title: $page_title,
                sub_url: $this->pageUrl($ref_id, $page_title),
            );
        }
    }

    /**
     * The deep link to one wiki page.
     *
     * `ilObjWikiGUI::getGotoLink()` rather than a string built here: the target it produces
     * (`wiki_<ref_id>_<url title>`) is what `ilObjWikiGUI::_goto()` parses, the URL-safe form of the
     * title is `ilWikiUtil::makeUrlTitle()`'s business and not ours, and both have changed across
     * ILIAS releases. It returns a relative link, so the host is prefixed the same way the ILIAS
     * core's own search does it.
     */
    private function pageUrl(int $ref_id, string $page_title): ?string
    {
        if ($page_title === '') {
            return null;
        }

        try {
            return rtrim(ILIAS_HTTP_PATH, '/') . '/' . \ilObjWikiGUI::getGotoLink($ref_id, $page_title);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for wiki page "%s" of ref_id=%d: %s',
                $page_title,
                $ref_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * The wiki's introduction, which is HTML from a rich text editor. It is left as it is here -
     * `buildLoadedContent()` normalizes the whole text, and that is where tags are stripped.
     */
    private function getIntroduction(int $ref_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT introduction FROM il_wiki_data WHERE id = %s',
            ['integer'],
            [\ilObject::_lookupObjectId($ref_id)],
        );

        $row = $db->fetchAssoc($set);

        return trim((string) ($row['introduction'] ?? ''));
    }

    /**
     * Every visible page of the wiki, one row at a time.
     *
     * Ordered by title, which is what makes the document set stable between two runs: `page_object`
     * has no meaningful order of its own, and a page whose `sub_id` stayed the same but whose
     * position moved would look changed to nothing here - but a stable order is what a reader of
     * the index expects, and it costs nothing to keep.
     *
     * There is no `max_content_chars` check left in this loop. It used to be here because every
     * page ended up in one string and the cap was the only thing standing between a large wiki and
     * the memory limit. Now each page is its own document, the cap applies to each of them, and
     * stopping early would mean silently not indexing pages - the exact failure W5 measured.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function pageRows(int $ref_id): \Generator
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT w.title, p.page_id, p.content FROM page_object AS p'
            . ' JOIN il_wiki_page AS w ON w.id = p.page_id AND w.lang = p.lang'
            . ' WHERE p.parent_id = %s AND p.parent_type = %s AND p.lang = %s'
            . ' AND ' . $this->pageIsVisibleCondition('p')
            . ' ORDER BY w.title',
            ['integer', 'text', 'text'],
            [\ilObject::_lookupObjectId($ref_id), self::PAGE_PARENT_TYPE, self::PAGE_LANG_DEFAULT],
        );

        while ($row = $db->fetchAssoc($set)) {
            yield $row;
        }
    }

    protected function pageParentTypes(): array
    {
        return [self::PAGE_PARENT_TYPE];
    }

    /**
     * The generic signature, plus the page titles.
     *
     * Renaming a wiki page changes `il_wiki_page.title`, which the generic signature - built from
     * `page_object` alone - cannot see. The titles are indexed as headings, so a rename has to
     * reach the index.
     *
     * @param list<string> $parent_types
     */
    protected function pageSignature(
        int $obj_id,
        array $parent_types,
        string $lang = self::PAGE_LANG_DEFAULT,
    ): string {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT title FROM il_wiki_page WHERE wiki_id = %s AND lang = %s ORDER BY id',
            ['integer', 'text'],
            [$obj_id, $lang],
        );

        $titles = [];
        while ($row = $db->fetchAssoc($set)) {
            $titles[] = (string) ($row['title'] ?? '');
        }

        return parent::pageSignature($obj_id, $parent_types, $lang)
            . '#' . $this->hashText(implode("\n", $titles));
    }
}
