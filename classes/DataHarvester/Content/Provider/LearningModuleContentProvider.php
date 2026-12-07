<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * An ILIAS learning module: one document for the module itself, and one per page.
 *
 * ## Why this type more than any other
 *
 * A learning module is what `max_content_chars` was written for - "objects made of many small
 * pieces", as `Config` puts it. It is also the type whose parts a reader most obviously thinks of
 * as separate things: a chapter page has a title, a place in the tree and a link of its own, and
 * answering "wo steht das" with the name of a two-hundred-page module is barely an answer.
 *
 * Since Part D each page is its own document, with the page id as `sub_id`, the page title as
 * `sub_title` and the `pg` goto target as its deep link.
 */
final class LearningModuleContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'lm';

    /** The COPage parent type a learning module's pages are stored under. */
    private const string PAGE_PARENT_TYPE = 'lm';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The module itself - its title and description. Its pages are documents of their own.
     */
    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);
        $type = $obj->getType();

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $obj->getTitle(),
            description: $obj->getDescription(),
            raw_text: $this->initObjectContent($obj),
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    /**
     * The module, then one document per page.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $module_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);

        foreach ($this->pageRows($ref_id) as $row) {
            $page_id = (int) $row['page_id'];
            $text = $this->extractPageText((string) $row['content'], $page_id, self::PAGE_PARENT_TYPE);

            if ($text === '') {
                continue;
            }

            $page_title = trim((string) ($row['title'] ?? ''));
            $heading = $page_title === '' ? '' : '# ' . $page_title . "\n";

            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: $type,
                url: $url,
                title: $module_title,
                description: $obj->getDescription(),
                raw_text: $this->initObjectContent($obj, $page_title === '' ? null : $page_title)
                    . 'Content: ' . $heading . $text . "\n",
                metadata: [
                    'ref_id' => $ref_id,
                    'type' => $type,
                ],
                sub_id: (string) $page_id,
                sub_title: $page_title,
                sub_url: $this->pageUrl($ref_id, $page_id),
            );
        }
    }

    /**
     * The deep link to one page of the module.
     *
     * The `pg` goto target, `pg_<page id>_<ref id>`, which `ilLMPageObjectGUI::_goto()` parses in
     * exactly that order. The reference id is passed even though `_goto()` can find one on its own:
     * a learning module can be referenced in several places, and without it the page opens in
     * whichever copy the loop over `ilObject::_getAllReferences()` reaches first - not necessarily
     * the one this hit came from, and not necessarily one the user may read.
     */
    private function pageUrl(int $ref_id, int $page_id): ?string
    {
        try {
            /** @var \ILIAS\StaticURL\Services $static_url */
            $static_url = $this->dic['static_url'];

            return (string) $static_url->builder()->build(
                'pg',
                new \ILIAS\Data\ReferenceId($page_id),
                [$ref_id],
            );
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for learning module page %d of ref_id=%d: %s',
                $page_id,
                $ref_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * Every visible page of the module, one row at a time.
     *
     * The titles come from `lm_data`, whose `obj_id` is the page id - not to be confused with the
     * learning module's own object id, which is `page_object.parent_id`.
     *
     * Ordered by page id so the document set is stable between runs. There is no
     * `max_content_chars` check left here: it used to stop the loop before the memory limit could
     * be reached, and stopping the loop now would mean silently leaving pages out of the index.
     * Each page is its own document and the cap applies to each of them, which is both cheaper and
     * honest.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function pageRows(int $ref_id): \Generator
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            "SELECT l.title, p.page_id, p.content"
            . " FROM page_object AS p"
            . " JOIN lm_data AS l ON p.page_id = l.obj_id"
            . " WHERE p.parent_id = %s AND p.parent_type = %s AND p.lang = %s"
            . " AND " . $this->pageIsVisibleCondition('p')
            . " ORDER BY l.obj_id",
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
     * A learning module puts its chapter and page titles into the indexed text, and those titles
     * live in `lm_data`, not in `page_object` - so nothing the generic hash looks at moves when one
     * is renamed. Worse, `ilLMObject::update()` writes `lm_data.title` **without** touching
     * `lm_data.last_update`, so even a timestamp on that table would not catch it (verified in the
     * ILIAS core). The titles themselves therefore go into the hash.
     *
     * This stays cheap: one query returning N short strings, against the alternative of parsing N
     * XML pages.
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
            "SELECT l.title FROM page_object AS p"
            . " JOIN lm_data AS l ON p.page_id = l.obj_id"
            . " WHERE p.parent_id = %s AND p.parent_type = %s AND p.lang = %s"
            . " AND " . $this->pageIsVisibleCondition('p')
            . " ORDER BY l.obj_id",
            ['integer', 'text', 'text'],
            [$obj_id, self::PAGE_PARENT_TYPE, $lang],
        );

        $titles = [];
        while ($row = $db->fetchAssoc($set)) {
            $titles[] = (string) ($row['title'] ?? '');
        }

        return parent::pageSignature($obj_id, $parent_types, $lang)
            . '#' . $this->hashText(implode("\n", $titles));
    }
}
