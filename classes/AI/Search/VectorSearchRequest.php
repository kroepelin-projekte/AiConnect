<?php

declare(strict_types=1);

namespace AiConnect\Search;

/**
 * One semantic search against the vector store.
 *
 * Deliberately carries no user id: a search always runs as the ILIAS user of the current request.
 * That user's roles are used as a prefilter inside the store and their read permission is verified
 * for every hit before it is returned, so a consumer cannot accidentally search "as somebody else".
 */
final readonly class VectorSearchRequest
{
    /**
     * @param string $query         the user's search phrase, unmodified
     * @param int    $limit         maximum number of *documents* returned (not chunks - several
     *                              chunks of the same document collapse into one hit). Since
     *                              sub-documents this is not the same as a number of objects: a
     *                              wiki whose pages are indexed separately can contribute several
     *                              hits, each naming the page it came from. A consumer that wants
     *                              one row per object groups the result by `ref_id` itself and asks
     *                              for a correspondingly larger limit
     * @param list<string> $object_types ILIAS object type keys ("crs", "file", ...) to restrict the
     *                              search to; an empty list means every indexed type
     * @param float  $min_score     cosine similarity below which a chunk is discarded as noise.
     *                              0.0 disables the cutoff. See the AiConnectSearch architecture
     *                              document for how a sensible value is measured - the raw scores
     *                              have no absolute meaning, they only compare within one model.
     */
    public function __construct(
        public string $query,
        public int $limit = 10,
        public array $object_types = [],
        public float $min_score = 0.0,
    ) {}
}
