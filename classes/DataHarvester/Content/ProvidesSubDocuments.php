<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * Implemented by a content provider whose objects are made of parts that deserve their own place in
 * the index - a wiki's pages, a glossary's terms, a learning module's pages.
 *
 * ## Why this is a second interface rather than a method on the first one
 *
 * `ObjectContentProviderInterface` is what every provider in this plugin implements, and most of
 * them have exactly one document to give. Adding `loadParts()` to it would have meant fourteen
 * providers implementing a method they do not need, for a capability three of them use. So the
 * split is the compatible shape, and it says something true as well - producing one
 * document per object is the normal case, and producing several is the exception that has to
 * announce itself.
 *
 * `AbstractContentProvider` already implements this, yielding the single document `load()` returns,
 * so a provider that extends it gets the default behaviour without knowing this interface exists.
 *
 * ## What a part costs and what it buys
 *
 * Each part becomes its own document: its own entry in `arIndexState`, its own chunks, its own row
 * in a result list and its own deep link. That is what fixes three things at once - the
 * `max_content_chars` cap stops cutting a large object's tail off, a chunk can no longer straddle
 * two pages, and a hit can point at the page that matched rather than at the wiki containing it.
 *
 * It also means the harvester can re-embed **one** changed page instead of all three hundred, which
 * is what makes a large wiki affordable to keep indexed at all.
 *
 * ## The rules a part has to follow
 *
 * 1. `sub_id` is stable across runs and unique within the object. An ILIAS id, never a title and
 *    never a position - both move when something unrelated is edited, and a moved id re-embeds a
 *    part that did not change.
 * 2. Every part of one object carries the same `ref_id`, `roles`, `path` and `offline` flag. They
 *    describe the object, and the access check and the sweep both work on the object.
 * 3. A part's `content_hash` covers everything about that part that can reach the payload - which
 *    `AbstractContentProvider::buildLoadedContent()` already sees to, including the path and the
 *    roles, so that moving the object re-indexes its parts.
 * 4. The object itself should still be one part, with `sub_id === null`, carrying its title,
 *    description and whatever introductory text it has. Otherwise a search for the wiki's *own*
 *    name has nothing to match.
 */
interface ProvidesSubDocuments
{
    /**
     * Every document this object contributes, the object's own first.
     *
     * This is called only when the object's cheap source hash says something changed, so it may do
     * real work - but it is called for the **whole** object even when one page changed, because the
     * harvester compares the parts it gets back against what it stored. Loading three hundred pages
     * from the database is cheap; embedding them is not, and that is the comparison this shape is
     * built around.
     *
     * A generator is welcome and preferred for large objects: it is what keeps the whole text of a
     * three-hundred-page wiki from having to be in memory at once.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable;
}
