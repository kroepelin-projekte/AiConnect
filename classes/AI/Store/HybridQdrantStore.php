<?php

declare(strict_types=1);

namespace AiConnect\Store;

use AiConnect\DataHarvester\Config;
use AiConnect\Sparse\TrigramSparseVectorizer;
use ilAiConnectPlugin;
use Symfony\AI\Platform\Vector\NullVector;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\VectorDocument;
use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Exception\UnsupportedQueryTypeException;
use Symfony\AI\Store\ManagedStoreInterface;
use Symfony\AI\Store\Query\HybridQuery;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\Query\VectorQuery;
use Symfony\AI\Store\StoreInterface;

/**
 * The Qdrant collection this plugin owns: one dense embedding and one character-trigram sparse
 * vector per chunk, in one collection, queried together.
 *
 * ## Why this exists instead of symfony/ai-qdrant-store
 *
 * That bridge knows exactly one unnamed `vector` per point. `setup()` refuses every option, `add()`
 * writes a single flat array, and `query()` sends a bare vector with no `using` clause. None of
 * that can express a collection with a *named* dense vector next to a *named* sparse one, and none
 * of it can express `prefetch` + fusion. Checked against the newest release of the package as well
 * (v0.13.0, same design), so this is not something a dependency bump removes.
 *
 * Replacing the bridge is what makes the hybrid schema possible at all, and it has to happen in one
 * step for every writer and reader of the collection: the moment the dense vector becomes a *named*
 * vector, a query that does not say `using: "dense"` stops matching anything. The chatbot's
 * similarity-search tool goes through this store too (AiConnect\Tools\Tool), which is why this class
 * answers `supports(HybridQuery::class)` - Symfony's Retriever then hands it the query text
 * alongside the embedding on its own, and the chatbot gets the hybrid retrieval without knowing it.
 *
 * ## What the two vectors are for
 *
 * The dense vector understands meaning and ignores spelling; it is blind to a fragment, because
 * half a word is not a shorter version of that word to an embedding model, it is a different token.
 * The sparse vector is character trigrams: it has no notion of a word boundary, so "dokum" overlaps
 * "Projektdokumentation" - which is the documented failure case Qdrant's own text-index tokenizers
 * cannot cover, and still cannot on 1.19 (the "ngram" tokenizer is not a variant it accepts).
 *
 * Neither is a fallback for the other. They are fused by rank, server-side, in one request.
 */
final class HybridQdrantStore implements StoreInterface, ManagedStoreInterface
{
    /**
     * The names the two vectors carry inside the collection. Changing either is a schema change and
     * needs the collection recreated - there is an administration action for that.
     */
    public const string DENSE_VECTOR = 'dense';
    public const string SPARSE_VECTOR = 'sparse';

    /**
     * Payload fields that appear in a `filter` clause and therefore earn an index. A field that is
     * only ever read back does not: indexing it costs write time and memory and buys nothing.
     *
     * - `roles`  is the access prefilter and is in every single search;
     * - `ref_id` is filtered once per changed object on every harvester run, so it sits on the
     *            write path, and it is also what makes the grouped search query affordable;
     * - `type`   is filtered when a consumer restricts the search, and read by the facet query that
     *            reports which types are indexed at all.
     * - `external_document_id` is what a search **groups by** since sub-documents, and what a
     *            re-index deletes by. Both are per-request and both would otherwise scan.
     */
    private const array PAYLOAD_INDEXES = [
        'roles' => 'keyword',
        'ref_id' => 'integer',
        'type' => 'keyword',
        'external_document_id' => 'keyword',
    ];

    private readonly TrigramSparseVectorizer $sparse_vectorizer;

    public function __construct(
        private readonly QdrantClient $client,
        private readonly string $collection,
        private readonly int $dense_dimensions,
        private readonly string $distance = 'Cosine',
        ?TrigramSparseVectorizer $sparse_vectorizer = null,
    ) {
        $this->sparse_vectorizer = $sparse_vectorizer ?? new TrigramSparseVectorizer();
    }

    // -----------------------------------------------------------------------------------------
    // Collection management
    // -----------------------------------------------------------------------------------------

    /**
     * Creates the collection if it is not there, and makes sure the payload indexes exist.
     *
     * An existing collection is never altered. Qdrant cannot add a vector field to a collection
     * that has points in it, and a collection created before the hybrid schema has its dense vector
     * stored *unnamed*, which no request this class sends can address. That case is therefore
     * reported rather than papered over: see hasCurrentSchema(), and the "recreate collection"
     * action in the plugin configuration that resolves it.
     *
     * @param array<mixed> $options accepted and ignored, so that this stays substitutable for the
     *                              Symfony store interface, which passes none
     */
    public function setup(array $options = []): void
    {
        $existing = $this->collectionInfo();

        if ($existing === null) {
            $this->client->request('PUT', $this->collectionPath(), [
                'vectors' => [
                    self::DENSE_VECTOR => [
                        'size' => $this->dense_dimensions,
                        'distance' => $this->distance,
                    ],
                ],
                'sparse_vectors' => [
                    // No "modifier": the weighting is decided when the vector is built, not by the
                    // server. See TrigramSparseVectorizer for why the score has to stay comparable
                    // to a fixed threshold instead of being rescaled against corpus statistics.
                    self::SPARSE_VECTOR => new \stdClass(),
                ],
            ]);
        } elseif (!$this->isHybridSchema($existing)) {
            ilAiConnectPlugin::getLogger()->error(sprintf(
                'The Qdrant collection "%s" predates the hybrid schema: its dense vector is unnamed '
                . 'and it has no sparse vector, so neither indexing nor searching can address it. '
                . 'Recreate the collection from the AiConnect plugin configuration and run the '
                . 'harvester again.',
                $this->collection,
            ));

            return;
        }

        $this->ensurePayloadIndexes();
    }

    /**
     * Whether the collection is there and has the two named vectors this class writes and reads.
     *
     * False therefore means one of two very different things - no collection at all, or a
     * collection in the pre-hybrid shape - and the caller that cares about the difference is the
     * configuration screen, which calls collectionInfo() itself.
     */
    public function hasCurrentSchema(): bool
    {
        $info = $this->collectionInfo();

        return $info !== null && $this->isHybridSchema($info);
    }

    /**
     * Throws the collection away and builds an empty one in the current schema.
     *
     * The only way to change the schema: Qdrant cannot add a vector field to a collection that
     * already holds points. Everything indexed is lost, which is why the only caller is an
     * administration action that says so and asks first, and why it clears ILIAS's own bookkeeping
     * of what has been indexed in the same step - otherwise the harvester would consider every
     * object up to date and never refill the empty collection.
     */
    public function recreate(): void
    {
        if ($this->collectionInfo() !== null) {
            $this->drop();
        }

        $this->setup();
    }

    /**
     * @return array<string, mixed>|null the collection's description, or null when there is none
     */
    public function collectionInfo(): ?array
    {
        $exists = $this->client->request('GET', $this->collectionPath() . '/exists');
        if (($exists['result']['exists'] ?? false) !== true) {
            return null;
        }

        $info = $this->client->request('GET', $this->collectionPath());

        return is_array($info['result'] ?? null) ? $info['result'] : null;
    }

    public function drop(array $options = []): void
    {
        $this->client->request('DELETE', $this->collectionPath());
    }

    /**
     * How many points the collection holds - every chunk, not every object. Zero when there is no
     * collection yet, rather than an error: `\Countable` callers do not expect one.
     */
    public function count(): int
    {
        if ($this->collectionInfo() === null) {
            return 0;
        }

        $response = $this->client->request('POST', $this->collectionPath() . '/points/count', ['exact' => true]);

        return (int) ($response['result']['count'] ?? 0);
    }

    // -----------------------------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------------------------

    /**
     * @param VectorDocumentInterface|VectorDocumentInterface[] $documents
     */
    public function add(VectorDocumentInterface|array $documents): void
    {
        if ($documents instanceof VectorDocumentInterface) {
            $documents = [$documents];
        }

        if ($documents === []) {
            return;
        }

        $points = [];
        foreach ($documents as $document) {
            $points[] = $this->toPoint($document);
        }

        $this->client->request('PUT', $this->collectionPath() . '/points?wait=true', ['points' => $points]);
    }

    /**
     * @param string|array<string> $ids
     * @param array<string, mixed> $options
     */
    public function remove(string|array $ids, array $options = []): void
    {
        $this->client->request(
            'POST',
            $this->collectionPath() . '/points/delete?wait=true',
            ['points' => is_string($ids) ? [$ids] : array_values($ids)],
        );
    }

    /**
     * Every chunk of one ILIAS object, by the object's reference id.
     *
     * Deleting by filter rather than by point id because the ids are derived from the content: a
     * re-indexed object produces a different number of chunks with different ids, so the only thing
     * that reliably identifies "everything that belonged to this object" is the payload field.
     */
    public function deleteByRefId(int $ref_id): void
    {
        $this->client->request('POST', $this->collectionPath() . '/points/delete?wait=true', [
            'filter' => ['must' => [['key' => 'ref_id', 'match' => ['value' => $ref_id]]]],
        ]);
    }

    /**
     * Deletes the points of several objects in one request.
     *
     * Used by the harvester's sweep for objects that were purged from ILIAS: nothing yields them
     * any more, so nobody deletes their points one by one. Qdrant's `any` match takes the whole
     * list, which keeps the sweep one round trip rather than one per orphan.
     *
     * @param list<int> $ref_ids
     */
    public function deleteByRefIds(array $ref_ids): void
    {
        if ($ref_ids === []) {
            return;
        }

        $this->client->request('POST', $this->collectionPath() . '/points/delete?wait=true', [
            'filter' => ['must' => [['key' => 'ref_id', 'match' => ['any' => array_values($ref_ids)]]]],
        ]);
    }

    /**
     * The chunks of individual **documents**, by the document ids the harvester keeps in
     * `arIndexState`.
     *
     * The unit of re-indexing since sub-documents. Editing one page of a three-hundred-page wiki
     * has to replace that page's chunks and leave the other two hundred and ninety-nine alone -
     * `deleteByRefId()` would throw away the whole wiki and cost three hundred embeddings to
     * rebuild, which is the cost this whole milestone exists to avoid.
     *
     * A document id written before sub-documents existed has the same shape it always had
     * (`<ref_id>_<obj_id>_<type>`), so points from an older version are addressable here too and
     * the upgrade needs no collection to be recreated.
     *
     * @param list<string> $document_ids
     */
    public function deleteByDocumentIds(array $document_ids): void
    {
        $document_ids = array_values(array_filter($document_ids, static fn(string $id): bool => $id !== ''));

        if ($document_ids === []) {
            return;
        }

        $this->client->request('POST', $this->collectionPath() . '/points/delete?wait=true', [
            'filter' => ['must' => [[
                'key' => 'external_document_id',
                'match' => ['any' => $document_ids],
            ]]],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function clear(array $options = []): void
    {
        $this->client->request(
            'POST',
            $this->collectionPath() . '/points/delete?wait=true',
            ['filter' => ['must' => []]],
        );
    }

    // -----------------------------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------------------------

    public function supports(string $queryClass): bool
    {
        return $queryClass === VectorQuery::class || $queryClass === HybridQuery::class;
    }

    /**
     * Answering a HybridQuery is the point of this class; a plain VectorQuery is still answered so
     * that a caller which only has an embedding is not forced into the hybrid path.
     *
     * Symfony's Retriever asks supports() before it builds a query and, seeing HybridQuery
     * supported, hands over the user's words next to the embedding without being told to. That is
     * how the chatbot's similarity-search tool gets hybrid retrieval with no change of its own.
     *
     * @param array{filter?: array<string, mixed>, limit?: int, offset?: int} $options
     *
     * @return iterable<VectorDocument>
     */
    public function query(QueryInterface $query, array $options = []): iterable
    {
        $limit = (int) ($options['limit'] ?? 10);
        $filter = $options['filter'] ?? null;
        $filter = is_array($filter) && $filter !== [] ? $filter : null;

        if ($query instanceof HybridQuery) {
            $payload = $this->hybridPayload(
                $query->getVector()->getData(),
                $query->getText(),
                $limit,
                $filter,
            );
        } elseif ($query instanceof VectorQuery) {
            $payload = [
                'query' => $query->getVector()->getData(),
                'using' => self::DENSE_VECTOR,
                'limit' => $limit,
            ];

            if ($filter !== null) {
                $payload['filter'] = $filter;
            }
        } else {
            throw new UnsupportedQueryTypeException($query::class, $this);
        }

        if (isset($options['offset'])) {
            $payload['offset'] = $options['offset'];
        }

        $payload['with_payload'] = true;
        // The stored vectors are of no use to a caller that already has the query - and a dense one
        // is 1024 floats per hit dragged back over the wire only to be discarded.
        $payload['with_vector'] = false;

        $response = $this->client->request('POST', $this->collectionPath() . '/points/query', $payload);

        foreach ($response['result']['points'] ?? [] as $point) {
            yield $this->toVectorDocument($point);
        }
    }

    /**
     * The two-branch retrieval, as one request.
     *
     * Each branch is a `prefetch` that produces its own ranked candidate list, and the outer query
     * is reciprocal rank fusion over the two. The dense branch carries the caller's score threshold
     * so that semantic noise is dropped where it is measured - as a cosine - rather than after
     * fusion, where the number is a rank sum and the threshold would mean nothing. The sparse branch
     * carries its own, because without one a query that matches nothing still hands rank 1 to
     * whatever text happens to share a trigram with it, and reciprocal rank fusion rewards rank 1
     * generously no matter how bad the match behind it is.
     *
     * The filter is repeated inside each branch as well as outside. Qdrant does push the outer
     * filter down into the prefetches - verified on 1.19.1 - but the access prefilter is not a place
     * to depend on an optimisation staying true across versions.
     *
     * @param list<float>               $dense
     * @param array<string, mixed>|null $filter
     *
     * @return array<string, mixed>
     */
    public function hybridPayload(array $dense, string $text, int $limit, ?array $filter = null): array
    {
        $dense_branch = [
            'query' => $dense,
            'using' => self::DENSE_VECTOR,
            'limit' => $limit,
        ];

        $prefetch = [$dense_branch];

        $sparse = $this->sparse_vectorizer->forQuery($text);
        if (!$sparse->isEmpty()) {
            $prefetch[] = [
                'query' => $sparse->toQdrant(),
                'using' => self::SPARSE_VECTOR,
                'limit' => $limit,
                'score_threshold' => Config::SPARSE_MIN_SCORE,
            ];
        }

        if ($filter !== null) {
            foreach ($prefetch as $index => $branch) {
                $prefetch[$index]['filter'] = $filter;
            }
        }

        $payload = [
            'prefetch' => $prefetch,
            'query' => ['fusion' => 'rrf'],
            'limit' => $limit,
        ];

        if ($filter !== null) {
            $payload['filter'] = $filter;
        }

        return $payload;
    }

    public function sparseVectorizer(): TrigramSparseVectorizer
    {
        return $this->sparse_vectorizer;
    }

    // -----------------------------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function toPoint(VectorDocumentInterface $document): array
    {
        $payload = $document->getMetadata()->getArrayCopy();

        $vector = [self::DENSE_VECTOR => $document->getVector()->getData()];

        // The chunk's own text, put there by TextSplitTransformer on the way in and read back by
        // the search as the result snippet. It is the only place the indexed text still exists at
        // this point, which is why the sparse vector is built here rather than in the harvester:
        // one place computes it, for every writer, and no caller can forget to.
        $text = (string) ($payload[Metadata::KEY_TEXT] ?? '');
        if ($text !== '') {
            $sparse = $this->sparse_vectorizer->forDocument($text);
            if (!$sparse->isEmpty()) {
                $vector[self::SPARSE_VECTOR] = $sparse->toQdrant();
            }
        }

        return [
            'id' => $document->getId(),
            'vector' => $vector,
            'payload' => $payload,
        ];
    }

    /**
     * @param array<string, mixed> $point
     */
    private function toVectorDocument(array $point): VectorDocument
    {
        return new VectorDocument(
            id: $point['id'] ?? '',
            vector: new NullVector(),
            metadata: new Metadata(is_array($point['payload'] ?? null) ? $point['payload'] : []),
            score: isset($point['score']) ? (float) $point['score'] : null,
        );
    }

    /**
     * A collection is in the hybrid schema when its dense vector is *named* and a sparse vector
     * exists next to it. A collection created by the Symfony bridge has neither: its `vectors` is a
     * flat `{size, distance}` rather than a map of names.
     *
     * @param array<string, mixed> $info
     */
    private function isHybridSchema(array $info): bool
    {
        $vectors = $info['config']['params']['vectors'] ?? [];
        $sparse = $info['config']['params']['sparse_vectors'] ?? [];

        return is_array($vectors)
            && isset($vectors[self::DENSE_VECTOR])
            && is_array($sparse)
            && array_key_exists(self::SPARSE_VECTOR, $sparse);
    }

    /**
     * Without an index Qdrant evaluates a filter by walking the payload of every candidate point -
     * the full-table-scan situation - and cannot use the filter to prune the vector index while
     * searching. Creating one that exists is harmless, but the collection is asked first so the
     * common case is one GET instead of three writes.
     *
     * A failure is logged and swallowed. Missing indexes make queries slower, not wrong, and
     * neither a harvester run nor a search may be aborted over one.
     */
    private function ensurePayloadIndexes(): void
    {
        try {
            $info = $this->client->request('GET', $this->collectionPath());
            $existing = array_keys($info['result']['payload_schema'] ?? []);

            foreach (self::PAYLOAD_INDEXES as $field => $schema) {
                if (in_array($field, $existing, true)) {
                    continue;
                }

                $this->client->request(
                    'PUT',
                    $this->collectionPath() . '/index?wait=true',
                    ['field_name' => $field, 'field_schema' => $schema],
                );
            }
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning(
                'Could not ensure Qdrant payload indexes: ' . $e->getMessage(),
            );
        }
    }

    private function collectionPath(): string
    {
        return 'collections/' . rawurlencode($this->collection);
    }
}
