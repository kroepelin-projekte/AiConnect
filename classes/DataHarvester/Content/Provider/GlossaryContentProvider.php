<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A glossary: one document for the glossary itself, and one for each of its terms.
 *
 * ## One document per term
 *
 * Since Part D a term is its own document with its own `sub_id`, `sub_title` and deep link. For a
 * glossary that is the most natural shape of all - a term and its definition were already a single
 * retrieval unit, they were simply glued to three hundred others before, and a hit can now open the
 * term itself instead of the glossary that holds it.
 *
 * ## Why this is the best-shaped content in the repository for a chatbot
 *
 * A term and its definition are a question and its answer, already written that way by a human and
 * already short enough to be one chunk. Nothing else the harvester indexes needs so little work to
 * become a useful retrieval unit.
 *
 * ## The shape of the data
 *
 * `glossary_term` holds the terms (id, glo_id, term, language, short_text, last_update). Since
 * ILIAS 9 each term has exactly one definition, stored as a COPage page under the parent type
 * `term` whose **page id is the term id** - not the id in the legacy `glossary_definition` table,
 * which that migration left behind.
 *
 * Only the glossary's *own* terms are indexed, those whose `glo_id` is this object. That is not a
 * restriction so much as the right answer for two ILIAS features: a **virtual** glossary aggregates
 * the terms of others, and a glossary may **reference** individual terms from another glossary. In
 * both cases the terms belong to - and are indexed with - the glossary that owns them, so nothing
 * is missed and nothing is indexed twice under two different links.
 */
final class GlossaryContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'glo';

    /** The COPage parent type a term's definition is stored under. */
    private const string PAGE_PARENT_TYPE = 'term';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The glossary itself - its title and description. Its terms are documents of their own.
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
     * The glossary, then one document per term.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $glossary_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);

        foreach ($this->termRows($ref_id) as $row) {
            $term_id = (int) $row['id'];
            $term = trim((string) ($row['term'] ?? ''));

            if ($term === '') {
                continue;
            }

            // The LEFT JOIN means a term without a definition page - or with one that is
            // deactivated - arrives here with no content at all rather than being dropped.
            $definition = $row['content'] === null
                ? ''
                : $this->extractPageText((string) $row['content'], $term_id, self::PAGE_PARENT_TYPE);

            if ($definition === '') {
                $definition = trim((string) ($row['short_text'] ?? ''));
            }

            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: $type,
                url: $url,
                title: $glossary_title,
                description: $obj->getDescription(),
                raw_text: $this->initObjectContent($obj, $term)
                    . 'Content: ## ' . $term . "\n" . $definition . "\n",
                metadata: [
                    'ref_id' => $ref_id,
                    'type' => $type,
                ],
                sub_id: (string) $term_id,
                sub_title: $term,
                sub_url: $this->termUrl($ref_id, $term_id),
            );
        }
    }

    /**
     * The deep link to one term.
     *
     * `git/<term id>/<glossary ref id>`, which is what `ilGlossaryTermGUI::_goto()` expects and
     * exactly what the ILIAS core's own search builds for a glossary subitem
     * (`Glossary/Search/SubitemPropertiesReader`). The `git` namespace takes the **term** id where
     * a reference id would normally go - that looks wrong and is nevertheless correct; the core
     * does the same, and the second segment is the glossary this term should be opened in.
     */
    private function termUrl(int $ref_id, int $term_id): ?string
    {
        try {
            /** @var \ILIAS\StaticURL\Services $static_url */
            $static_url = $this->dic['static_url'];

            return (string) $static_url->builder()->build(
                'git',
                new \ILIAS\Data\ReferenceId($term_id),
                [$ref_id],
            );
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for glossary term %d of ref_id=%d: %s',
                $term_id,
                $ref_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * Every term of the glossary with its definition page, one row at a time.
     *
     * A term whose definition page is empty falls back to `short_text`. That column is normally
     * derived from the definition (`ilGlossaryTerm::updateShortText()`), so using it as well would
     * mean indexing the first two hundred characters of every definition twice - but where there is
     * no definition it is the only text the term has.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function termRows(int $ref_id): \Generator
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT t.id, t.term, t.short_text, p.content FROM glossary_term AS t'
            . ' LEFT JOIN page_object AS p'
            . '   ON p.page_id = t.id AND p.parent_type = %s AND p.lang = %s'
            . '   AND ' . $this->pageIsVisibleCondition('p')
            . ' WHERE t.glo_id = %s'
            . ' ORDER BY t.term',
            ['text', 'text', 'integer'],
            [self::PAGE_PARENT_TYPE, self::PAGE_LANG_DEFAULT, \ilObject::_lookupObjectId($ref_id)],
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
     * Built from `glossary_term` rather than from `page_object`.
     *
     * The generic signature counts pages whose `parent_id` is the object - and a definition page's
     * `parent_id` is the glossary, so that much would work. What it cannot see is the terms
     * themselves: adding, renaming or deleting one changes `glossary_term` and nothing else, and
     * the term is indexed as a heading. `ilGlossaryTerm::update()` maintains `last_update`, so the
     * count and the newest timestamp between them cover every case.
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
            'SELECT COUNT(*) AS terms, MAX(last_update) AS newest FROM glossary_term WHERE glo_id = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        return parent::pageSignature($obj_id, $parent_types, $lang)
            . '#' . ((string) ($row['terms'] ?? '0')) . '@' . ((string) ($row['newest'] ?? ''));
    }
}
