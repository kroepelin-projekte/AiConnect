<?php

declare(strict_types=1);

namespace AiConnect\Search;

/**
 * One ILIAS object that matched a search, together with the chunk of its indexed content that
 * matched best.
 *
 * Every field is taken from the Qdrant payload the DataHarvester wrote, which means it reflects the
 * state of the object at its last indexing run and can be stale - most visibly the title of an
 * object renamed since. Consumers that need current data should re-read it from ILIAS by $ref_id;
 * the payload is there so a result list can be rendered without one database round trip per hit.
 *
 * ## The three numbers, and why there are three
 *
 * A hybrid search has no single "relevance". It asks two questions that are not measured in the
 * same unit - *does this text mean what was asked* and *does this text contain what was typed* -
 * and then orders by a third number that is derived from neither, only from the two ranks. Folding
 * all of that into one field would have meant silently changing what $score means, and every
 * consumer's threshold with it. So each number is its own field and says what it is:
 *
 * | field           | what it measures                                   | comparable across queries? |
 * |-----------------|----------------------------------------------------|----------------------------|
 * | `$score`        | cosine similarity of the best chunk                | yes, within one model      |
 * | `$lexical_score`| how much of the query's text occurs in that chunk  | yes                        |
 * | `$fused_score`  | the reciprocal rank fusion that decided the order  | **no** - ranks, not values |
 *
 * A consumer that wants to *show* a similarity should show `$score`. One that wants to order should
 * keep the order this list already has. One that wants to explain *why* an object is in the list
 * can read `$lexical_score`: above zero means the words really are in the text.
 */
final readonly class VectorSearchHit
{
    /**
     * @param int    $ref_id      reference id of the matching object; the caller's read permission
     *                            for it has already been verified
     * @param int    $obj_id      object id of the same object
     * @param string $type        ILIAS object type key, e.g. "crs", "file", "copa"
     * @param string $type_name   human readable type name as it was indexed
     * @param string $title       object title at indexing time
     * @param string $description object description at indexing time, may be empty
     * @param string $url         goto link recorded at indexing time
     * @param float  $score       cosine similarity of the best matching chunk, roughly 0.3 (noise)
     *                            to 1.0 (identical text); comparable only within one embedding
     *                            model. A hit the lexical half found and the semantic half did not
     *                            still carries its real, low cosine here rather than nothing
     * @param string $chunk_text  the indexed text chunk that produced $score, suitable as a snippet
     * @param string $path        where the object sits in the repository at indexing time, as a
     *                            readable chain of ancestor titles ending in the object itself
     *                            ("Magazin > Kurs Projektmanagement > Materialien"). Empty for a
     *                            hit indexed before this field existed, so treat it as optional
     * @param bool   $offline     whether the object was offline when it was indexed. Offline
     *                            objects are indexed on purpose - an author may open one and wants
     *                            to find it - and a caller never has to act on this flag, because
     *                            a user without write permission cannot receive such a hit at all:
     *                            `ilAccess::checkAccess('read', …)` answers false for them and has
     *                            already run. It is here so a result list can *label* the row for
     *                            the author who can see it
     * @param float  $fused_score what actually decided this hit's position in the list: Qdrant's
     *                            reciprocal rank fusion over the two retrieval branches, at most 1.0
     *                            when a chunk led both of them. Built from ranks, so it says nothing
     *                            about quality and cannot be compared between two queries. 0.0 when
     *                            no fusion happened, i.e. when the query produced no lexical vector
     *                            at all and the search was purely semantic
     * @param float  $lexical_score how much of the query occurs literally in $chunk_text: 1.0 when
     *                            every character trigram of the query is there, 0.75 for three
     *                            quarters of them, 0.0 when the two share nothing. Unlike a cosine
     *                            this needs no model and no corpus to interpret - it is the number
     *                            that lets a caller say "this matched because the words are in the
     *                            title" instead of guessing
     * @param string|null $sub_title the name of the **part** of the object this hit came from - a
     *                            wiki page, a glossary term, a learning module page. Null for a hit
     *                            from an object that is one document, which is most types and every
     *                            hit indexed before sub-documents existed. `$title` always names
     *                            the object, so a result list can group by it and show this inside
     * @param string|null $sub_url deep link to that part, built from ILIAS's own goto targets. Null
     *                            under the same conditions as `$sub_title`, and also when the part
     *                            has no linkable identity - a wiki page without a title, say. Use
     *                            `targetUrl()` rather than choosing between this and `$url` by hand
     */
    public function __construct(
        public int $ref_id,
        public int $obj_id,
        public string $type,
        public string $type_name,
        public string $title,
        public string $description,
        public string $url,
        public float $score,
        public string $chunk_text,
        public float $fused_score = 0.0,
        public float $lexical_score = 0.0,
        public string $path = '',
        public bool $offline = false,
        public ?string $sub_title = null,
        public ?string $sub_url = null,
    ) {}

    /**
     * The title to show, and the link to follow: the part's where there is one, the object's
     * otherwise.
     *
     * Two convenience methods rather than folding the sub fields into `$title` and `$url` when the
     * harvester writes them. A consumer that wants to group its result list by object needs both
     * halves - "AiConnect Testwiki" to group under and "Baiserhaube" to show inside the group - and
     * a `$title` that silently meant one or the other, depending on the type, would make that
     * impossible to write.
     */
    public function displayTitle(): string
    {
        return $this->sub_title !== null && $this->sub_title !== ''
            ? $this->title . ' > ' . $this->sub_title
            : $this->title;
    }

    public function targetUrl(): string
    {
        return $this->sub_url !== null && $this->sub_url !== '' ? $this->sub_url : $this->url;
    }

    /**
     * Whether the words that were typed actually occur in the chunk that matched.
     *
     * The threshold is the one the lexical branch itself was filtered by, so this answers exactly
     * "was this hit good enough for the lexical half", not "is there some trigram in common".
     */
    public function matchedLexically(): bool
    {
        return $this->lexical_score >= \AiConnect\DataHarvester\Config::SPARSE_MIN_SCORE;
    }
}
