<?php

declare(strict_types=1);

namespace AiConnect\Search;

use AiConnect\Config\Secrets;
use AiConnect\DataHarvester\Config;
use AiConnect\Platform\ModelId;
use AiConnect\PlatformFactory;
use AiConnect\PluginIdentity;
use AiConnect\Sparse\SparseVector;
use AiConnect\Sparse\TrigramSparseVectorizer;
use AiConnect\Store\HybridQdrantStore;
use AiConnect\Store\QdrantClient;
use AiConnect\Store\QdrantException;
use AiConnect\Usage\TokenUsageHandler;
use DateTimeImmutable;
use ilAiConnectPlugin;
use ILIAS\DI\Container as DicContainer;
use ilSetting;
use Symfony\AI\Store\Document\Vectorizer;

/**
 * Hybrid search over the Qdrant collection the DataHarvester maintains.
 *
 * Two retrievals happen, inside Qdrant, in one request:
 *
 * 1. **Semantic.** The query is embedded and compared against the stored chunk embeddings. This
 *    understands meaning, tolerates typos and crosses languages - and is blind to a fragment,
 *    because half a word is not a shorter version of that word to an embedding model but a
 *    different token with no meaning attached. Measured here: "dokum" ranked the one file whose
 *    title contains the word ninth, behind seven objects with no content at all.
 * 2. **Lexical.** The same query as a character-trigram sparse vector, compared against the trigram
 *    vector stored next to each chunk. Trigrams have no notion of a word boundary, so a fragment
 *    that starts in the middle of a German compound still overlaps - the case Qdrant's own text
 *    index cannot cover, because all of its tokenizers match from a word boundary and it still
 *    rejects an "ngram" tokenizer on 1.19.
 *
 * Qdrant fuses the two ranked lists by reciprocal rank fusion and returns one ordered result. A
 * second, tiny request then asks it what each of the surviving chunks scored in each branch on its
 * own, so that a consumer gets a real cosine to show and a real lexical score to explain with,
 * instead of one blended number that means neither. That request is restricted to the point ids
 * already decided on, so it scores at most a few dozen points and touches no index.
 *
 * Two filters narrow the result, and they do very different jobs:
 *
 * 1. The `roles` payload filter inside the store is a *performance prefilter*. It reflects which
 *    roles had read access when the object was last indexed, so it can be stale, and it is not
 *    trusted for anything. It exists so that a query does not have to score content the user
 *    almost certainly may not see.
 * 2. The RBAC check on every surviving hit is the *authority*. It runs per request, against live
 *    permissions, and decides what is returned.
 *
 * Requests go to Qdrant directly rather than through Symfony AI's store bridge, because that bridge
 * always asks for the stored vector back (1024 floats per hit that are then thrown away), offers no
 * way to pass a score threshold or to select payload fields, and cannot express named vectors,
 * prefetch or fusion at all.
 */
final class QdrantVectorSearch implements VectorSearchInterface
{
    /**
     * Hits the user may not read are dropped after the store has answered, so asking for exactly
     * the wanted number of groups would regularly return too few. Over-fetching by this factor
     * costs nothing measurable - the work Qdrant does is dominated by scoring, not by how many of
     * the best groups it hands back.
     */
    private const int FETCH_FACTOR = 3;

    /** Absolute ceiling for the above, so a large limit cannot ask the store for everything. */
    private const int MAX_FETCH = 100;

    /** A search happens while somebody is typing; a slow store must fail rather than block a page. */
    private const float STORE_TIMEOUT_SECONDS = 5.0;

    /** Far above the number of object types ILIAS has; a bound, not a limit anybody should reach. */
    private const int MAX_OBJECT_TYPES = 200;

    /**
     * Payload fields the result list needs. Asking for a list instead of `true` leaves the indexed
     * `roles` behind, which are of no use to a consumer, and keeps the response small.
     */
    private const array PAYLOAD_FIELDS = [
        'ref_id',
        'obj_id',
        'type',
        'type_name',
        'title',
        'description',
        'url',
        'path',
        'offline',
        'sub_title',
        'sub_url',
        '_text',
    ];

    private ?QdrantClient $client = null;
    private ?QueryVectorCache $vector_cache = null;
    private ?TrigramSparseVectorizer $sparse_vectorizer = null;

    public function __construct(
        private readonly ilSetting $settings,
        private readonly DicContainer $dic,
    ) {}

    public function isAvailable(): bool
    {
        if (!$this->settings->get('store_active')) {
            return false;
        }

        foreach (['store_host', 'embeddings_model'] as $key) {
            if ((string) $this->settings->get($key, '') === '') {
                return false;
            }
        }

        // The two keys are not settings - they come from the plugin's .env file. A search needs
        // both: the store's to reach the collection and the platform's to embed the query.
        return Secrets::storeApiKey() !== '' && Secrets::platformApiKey() !== '';
    }

    public function search(PluginIdentity $identity, VectorSearchRequest $request): array
    {
        $query = trim($request->query);
        if ($query === '' || $request->limit < 1) {
            return [];
        }

        if (!$this->isAvailable()) {
            throw new VectorSearchException('The vector store is not configured or not active.');
        }

        $dense = $this->embed($identity, $query);
        $sparse = $this->sparseVectorizer()->forQuery($query);

        $candidates = $this->candidatesOf($this->queryStore($dense, $sparse, $request));
        $scores = $this->branchScores($candidates, $dense, $sparse);
        $candidates = $this->ordered($candidates, $scores);

        return $this->toHits(
            $this->accessible($this->relevant($candidates, $scores, $request->min_score), $request->limit),
            $scores,
        );
    }

    public function getIndexedObjectTypes(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        try {
            // Qdrant can enumerate the distinct values of an indexed payload field without touching
            // a single vector - which is why the `type` payload index earns its keep a second time.
            $decoded = $this->requestStore('facet', [
                'key' => 'type',
                'limit' => self::MAX_OBJECT_TYPES,
            ]);
        } catch (VectorSearchException) {
            // Already logged. A type filter is a convenience; a caller that cannot get one should
            // fall back to its own list, not show an error.
            return [];
        }

        $types = [];
        foreach ($decoded['result']['hits'] ?? [] as $hit) {
            $type = (string) ($hit['value'] ?? '');
            if ($type !== '') {
                $types[] = $type;
            }
        }

        sort($types);

        return $types;
    }

    /**
     * @return list<float>
     *
     * @throws VectorSearchException
     */
    private function embed(PluginIdentity $identity, string $query): array
    {
        $model_name = $this->embeddingModel();

        $cached = $this->vectorCache()->get($model_name, $query);
        if ($cached !== null) {
            // No provider call happened, so no tokens were spent - recording usage here would bill
            // the caller for a request that never left the server.
            return $cached;
        }

        try {
            $platform = (new PlatformFactory($this->settings))->getEmbeddingPlatform();
            // No 'dimensions' option - see DataHarvesterService::flushBatchToVectorStore() for why.
            $vector = (new Vectorizer($platform, $model_name))->vectorize($query);
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->error(sprintf(
                'Vector search could not embed the query: %s',
                $e->getMessage(),
            ));
            throw new VectorSearchException('Embedding the search query failed.', 0, $e);
        }

        /** @var list<float> $data */
        $data = $vector->getData();

        $this->recordEmbeddingUsage($identity, $model_name, $query);
        $this->vectorCache()->set($model_name, $query, $data);

        return $data;
    }

    /**
     * Asks the store for the best matching *documents*.
     *
     * Grouping is done by Qdrant rather than here, which matters more than it sounds: a document is
     * indexed as many content chunks, and a long one contributes dozens of them. Fetching the best
     * N points and folding them afterwards means a single large file can fill the whole result with
     * its own chunks and hide everything else - measured on the test collection, the 25 best points
     * for a query all belonged to one PDF. The grouped query returns the best chunk of each of the
     * best N documents instead, so the number of chunks a document happens to have no longer
     * decides how much the user gets to see.
     *
     * The group key is `external_document_id`, not `ref_id`. Before sub-documents the two were the
     * same thing; now a wiki is one document plus one per page, and grouping by the object would
     * undo that.
     *
     * Note what is *not* here: the caller's `min_score`. Putting it on the semantic branch as a
     * `score_threshold` reads like the obvious thing and is wrong, because a branch a hit is
     * excluded from is also a branch it gets no rank from - so an object just under the floor
     * semantically drops to *only* its lexical rank and ties with whatever led the semantic list.
     * Measured on this installation: with the threshold in the prefetch, "dokum" tied the file
     * whose name contains it against an unrelated category and lost the tie. Both branches
     * therefore rank everything they find, and the floor is applied to the fused list afterwards -
     * see relevant().
     *
     * @param list<float> $dense
     *
     * @return list<array<string, mixed>> raw Qdrant groups, ordered by fused rank, best first
     *
     * @throws VectorSearchException
     */
    private function queryStore(array $dense, SparseVector $sparse, VectorSearchRequest $request): array
    {
        $fetch = min(self::MAX_FETCH, $request->limit * self::FETCH_FACTOR);

        $prefetch = [[
            'query' => $dense,
            'using' => HybridQdrantStore::DENSE_VECTOR,
            'limit' => $fetch,
        ]];

        if (!$sparse->isEmpty()) {
            $prefetch[] = [
                'query' => $sparse->toQdrant(),
                'using' => HybridQdrantStore::SPARSE_VECTOR,
                'limit' => $fetch,
                // The lexical branch does carry a floor, and it is not the caller's: it is the
                // fixed coverage threshold from Config. Without it a query that matches nothing
                // lexically still hands rank one to whichever text happens to share a few trigrams
                // with it, and reciprocal rank fusion is generous to rank one. This is what keeps
                // "xqzzy flurbl" from returning a confident first result.
                'score_threshold' => Config::SPARSE_MIN_SCORE,
            ];
        }

        $filter = $this->buildFilter($request);

        if ($filter !== []) {
            foreach ($prefetch as $index => $branch) {
                $prefetch[$index]['filter'] = $filter;
            }
        }

        $payload = [
            'prefetch' => $prefetch,
            // Reciprocal rank fusion rather than a weighted sum of the two scores: there is no
            // exchange rate between a cosine similarity and "these characters occur here", and
            // inventing one means a constant to re-tune for every embedding model.
            'query' => ['fusion' => 'rrf'],
            // The **document**, not the object. Since sub-documents a wiki is not one document but
            // three hundred and one, and grouping by `ref_id` would collapse them back into a single
            // row - throwing away the identity and the deep link the whole milestone exists to
            // produce. Several pages of one wiki may therefore appear next to each other, which is
            // the intended result: a consumer that wants one row per object groups by `ref_id`
            // itself, and it can only do that if it is given the pages in the first place.
            'group_by' => 'external_document_id',
            'limit' => $fetch,
            // One chunk per document is all a result row shows; the rest would only be paid for.
            'group_size' => 1,
            'with_payload' => self::PAYLOAD_FIELDS,
            'with_vector' => false,
        ];

        if ($filter !== []) {
            // Qdrant does push an outer filter down into the prefetches - verified on 1.19.1 - but
            // the access prefilter is not a place to rely on an optimisation staying true.
            $payload['filter'] = $filter;
        }

        $decoded = $this->requestStore('points/query/groups', $payload);

        return array_values($decoded['result']['groups'] ?? []);
    }

    /**
     * The best chunk of each object the fusion returned, in the order it returned them.
     *
     * @param list<array<string, mixed>> $groups one group per object, each carrying its best chunk
     *
     * @return list<array{id: string, payload: array<string, mixed>, fused_score: float}>
     */
    private function candidatesOf(array $groups): array
    {
        $candidates = [];

        foreach ($groups as $group) {
            $point = $group['hits'][0] ?? null;
            if (!is_array($point)) {
                continue;
            }

            $payload = is_array($point['payload'] ?? null) ? $point['payload'] : [];

            if ((int) ($payload['ref_id'] ?? 0) <= 0) {
                continue;
            }

            $candidates[] = [
                'id' => (string) ($point['id'] ?? ''),
                'payload' => $payload,
                'fused_score' => (float) ($point['score'] ?? 0.0),
            ];
        }

        return $candidates;
    }

    /**
     * Breaks the ties reciprocal rank fusion leaves behind, deterministically.
     *
     * Qdrant returns the fused list in its own order, and that order is only defined as far as the
     * fused score is: RRF adds up ranks, so `1/(k+1)` and `1/(k+2)` collide constantly once the
     * collection holds a few hundred documents, and everything at the same rank sum comes back in
     * whatever order the engine happened to build the group in. Measured on this installation: the
     * same query, run twice, put three different documents in first place, and the one carrying an
     * exact lexical match (coverage 1.00) landed third behind two that covered 0.70 of it.
     *
     * Two things are wrong with that and both are fixed here. A result list that reorders itself
     * between two identical requests is not something a consumer can cache, paginate or test
     * against. And where the fusion genuinely cannot separate two documents, the branch scores can:
     * they are already fetched by `branchScores()` for the hit contract, so using them to order a
     * tie costs nothing.
     *
     * The order of the keys is the order of the argument: lexical coverage first, because a
     * document that literally contains the query is the one result a user can verify with their own
     * eyes; the cosine second; the point id last, so that two documents which are equal in every
     * score still come back the same way every time.
     *
     * @param list<array{id: string, payload: array<string, mixed>, fused_score: float}> $candidates
     * @param array{dense: array<string, float>, sparse: array<string, float>} $scores
     *
     * @return list<array{id: string, payload: array<string, mixed>, fused_score: float}>
     */
    private function ordered(array $candidates, array $scores): array
    {
        usort(
            $candidates,
            static fn(array $a, array $b): int
                => $b['fused_score'] <=> $a['fused_score']
                ?: ($scores['sparse'][$b['id']] ?? 0.0) <=> ($scores['sparse'][$a['id']] ?? 0.0)
                ?: ($scores['dense'][$b['id']] ?? 0.0) <=> ($scores['dense'][$a['id']] ?? 0.0)
                ?: strcmp($a['id'], $b['id']),
        );

        return $candidates;
    }

    /**
     * Applies the caller's relevance floor - to the semantic half of the result only.
     *
     * A vector search always returns the nearest neighbours, and "nearest" does not mean "near":
     * without a floor the store answers every query confidently, including the meaningless ones.
     * `min_score` is that floor, and it is a cosine, so it can only be applied to a cosine.
     *
     * A hit the lexical branch found survives it regardless. That is not a loophole, it is the
     * point: a title the user can read with their own eyes has no similarity to be far below
     * anything, and discarding it because some *other* object embedded well would throw away the
     * one result they can verify themselves. The condition is deliberately the lexical branch's own
     * threshold rather than "greater than zero" - a trigram or two in common is a coincidence, not
     * a match.
     *
     * @param list<array{id: string, payload: array<string, mixed>, fused_score: float}> $candidates
     * @param array{dense: array<string, float>, sparse: array<string, float>} $scores
     *
     * @return list<array{id: string, payload: array<string, mixed>, fused_score: float}>
     */
    private function relevant(array $candidates, array $scores, float $min_score): array
    {
        if ($min_score <= 0.0) {
            return $candidates;
        }

        return array_values(array_filter(
            $candidates,
            static fn(array $candidate): bool
                => ($scores['dense'][$candidate['id']] ?? 0.0) >= $min_score
                || ($scores['sparse'][$candidate['id']] ?? 0.0) >= Config::SPARSE_MIN_SCORE,
        ));
    }

    /**
     * Drops what the user may not read and keeps the best $limit of the rest.
     *
     * @param list<array{id: string, payload: array<string, mixed>, fused_score: float}> $candidates
     *
     * @return list<array{id: string, payload: array<string, mixed>, fused_score: float}>
     */
    private function accessible(array $candidates, int $limit): array
    {
        $accessible = [];

        foreach ($candidates as $candidate) {
            if (count($accessible) >= $limit) {
                break;
            }

            // The authority on what this user may see. Since sub-documents a ref_id can appear
            // several times in one result - three pages of one wiki - so this is now asked more
            // than once per object; memoising it here would be the wrong place regardless, because
            // the answer belongs to a user and a request, and ilAccess already caches it for
            // exactly that scope. Objects deleted since the last indexing run fail this check too,
            // which is what keeps stale payload entries out of the result.
            if (!$this->dic->access()->checkAccess('read', '', (int) $candidate['payload']['ref_id'])) {
                continue;
            }

            $accessible[] = $candidate;
        }

        return $accessible;
    }

    /**
     * Asks what each surviving chunk scored in each branch on its own.
     *
     * The fused score decides the order and is the right number for that, but it is built from
     * ranks: it cannot say how similar anything actually is, and two queries' fused scores are not
     * comparable. Both real scores are needed - one to apply the caller's relevance floor to, one
     * to decide whether a hit under that floor is there because the words really do occur in it -
     * and consumers want both to show and to explain with. So they are fetched, once, restricted to
     * exactly the point ids the fusion already settled on. Qdrant then scores at most MAX_FETCH
     * points by brute force with no index involved, which is why this costs a round trip and not a
     * search.
     *
     * Both branches go in one batch request. A missing entry is not an error: the sparse branch
     * only returns points that share a trigram with the query, and "shares nothing" is the answer
     * zero.
     *
     * @param list<array{id: string, payload: array<string, mixed>, fused_score: float}> $candidates
     * @param list<float> $dense
     *
     * @return array{dense: array<string, float>, sparse: array<string, float>}
     */
    private function branchScores(array $candidates, array $dense, SparseVector $sparse): array
    {
        $empty = ['dense' => [], 'sparse' => []];

        if ($candidates === []) {
            return $empty;
        }

        $ids = array_column($candidates, 'id');
        $restriction = ['must' => [['has_id' => array_values($ids)]]];

        $searches = [[
            'query' => $dense,
            'using' => HybridQdrantStore::DENSE_VECTOR,
            'filter' => $restriction,
            'limit' => count($ids),
            'with_payload' => false,
            'with_vector' => false,
        ]];

        if (!$sparse->isEmpty()) {
            $searches[] = [
                'query' => $sparse->toQdrant(),
                'using' => HybridQdrantStore::SPARSE_VECTOR,
                'filter' => $restriction,
                'limit' => count($ids),
                'with_payload' => false,
                'with_vector' => false,
            ];
        }

        try {
            $decoded = $this->requestStore('points/query/batch', ['searches' => $searches]);
        } catch (VectorSearchException) {
            // Already logged. Returning no scores means every hit reports a cosine of 0.0 and, when
            // the caller set a floor, relevant() lets nothing through - the search degrades to
            // empty rather than to a list whose numbers are made up.
            return $empty;
        }

        return [
            'dense' => $this->scoresById($decoded['result'][0] ?? []),
            'sparse' => $this->scoresById($decoded['result'][1] ?? []),
        ];
    }

    /**
     * @param array<string, mixed> $result one entry of a batch query response
     *
     * @return array<string, float> point id => score
     */
    private function scoresById(array $result): array
    {
        $scores = [];

        foreach ($result['points'] ?? [] as $point) {
            $id = $point['id'] ?? null;
            if ($id === null) {
                continue;
            }

            $scores[(string) $id] = (float) ($point['score'] ?? 0.0);
        }

        return $scores;
    }

    /**
     * @param list<array{id: string, payload: array<string, mixed>, fused_score: float}> $candidates
     * @param array{dense: array<string, float>, sparse: array<string, float>} $branch_scores
     *
     * @return list<VectorSearchHit>
     */
    private function toHits(array $candidates, array $branch_scores): array
    {
        $hits = [];

        foreach ($candidates as $candidate) {
            $id = $candidate['id'];
            $payload = $candidate['payload'];

            $hits[] = new VectorSearchHit(
                ref_id: (int) ($payload['ref_id'] ?? 0),
                obj_id: (int) ($payload['obj_id'] ?? 0),
                type: (string) ($payload['type'] ?? ''),
                type_name: (string) ($payload['type_name'] ?? ''),
                title: (string) ($payload['title'] ?? ''),
                description: (string) ($payload['description'] ?? ''),
                url: (string) ($payload['url'] ?? ''),
                score: $branch_scores['dense'][$id] ?? 0.0,
                chunk_text: $this->contentOf((string) ($payload['_text'] ?? '')),
                fused_score: $candidate['fused_score'],
                lexical_score: $branch_scores['sparse'][$id] ?? 0.0,
                path: (string) ($payload['path'] ?? ''),
                offline: (bool) ($payload['offline'] ?? false),
                sub_title: $this->optionalString($payload['sub_title'] ?? null),
                sub_url: $this->optionalString($payload['sub_url'] ?? null),
            );
        }

        return $hits;
    }

    /**
     * A payload string that is allowed to be absent.
     *
     * Absent is the normal case, not an error: every point written before sub-documents existed has
     * no `sub_title`, and so does every hit from a type that is one document. An empty string is
     * folded into null as well, because a wiki page without a title has nothing to show and a
     * consumer should not have to distinguish the two.
     */
    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * One POST to the collection's REST endpoint.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the decoded response body
     *
     * @throws VectorSearchException
     */
    private function requestStore(string $endpoint, array $payload): array
    {
        try {
            return $this->client()->request(
                'POST',
                sprintf('collections/%s/%s', rawurlencode(Config::COLLECTION_NAME), $endpoint),
                $payload,
            );
        } catch (QdrantException $e) {
            ilAiConnectPlugin::getLogger()->error(sprintf(
                'Vector search request to "%s" failed: %s',
                $endpoint,
                $e->getMessage(),
            ));
            throw new VectorSearchException('Querying the vector store failed.', 0, $e);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function buildFilter(VectorSearchRequest $request): array
    {
        $conditions = [];

        $roles = $this->currentUserRoles();
        if ($roles !== []) {
            // An empty role list would have to be expressed as "match nothing", which is not what a
            // prefilter is for - in that case the RBAC check below is left to do the whole job.
            $conditions[] = ['key' => 'roles', 'match' => ['any' => $roles]];
        }

        if ($request->object_types !== []) {
            $conditions[] = [
                'key' => 'type',
                'match' => ['any' => array_values(array_map('strval', $request->object_types))],
            ];
        }

        return $conditions === [] ? [] : ['must' => $conditions];
    }

    /**
     * Strips the object header the DataHarvester writes in front of every indexed text.
     *
     * The header exists for the embedding's benefit: it gives a chunk a little context about the
     * object it came from, and removing it from the *index* was tried and measurably worsened
     * relevance. It is of no use to a consumer, though. Everything in it is already a field of this
     * hit - title, description, type - and for an object with little content of its own the header
     * *is* the whole chunk, so a caller quoting `chunk_text` as an excerpt ends up showing a block
     * of metadata instead of a reason the object matched.
     *
     * Matched literally against the format initObjectContent() produces rather than by a general
     * "looks like a key-value line" rule, so that a document whose own first line happens to read
     * "Titel: ..." keeps it. If that format ever changes, this stops matching and the caller sees
     * the header again - visibly wrong rather than silently eating content.
     */
    private function contentOf(string $chunk): string
    {
        $stripped = preg_replace(
            '/\A\s*Title:[^\v]*\v+Description:[^\v]*\v+Type:[^\v]*'
                // Location is written only when the repository path could be resolved, so it is
                // optional - and so are the two lines it replaced, because a point indexed before
                // that change still carries them until the next full harvest has been through.
                . '(?:\v+Location:[^\v]*)?'
                . '(?:\v+Created At:[^\v]*)?(?:\v+Offline:[^\v]*)?'
                // The end of the string counts as the end of the last header line. An object with
                // no extractable text of its own - an image, an empty page - is indexed as the
                // header and nothing else, and whatever stored it dropped the trailing break. That
                // chunk is *entirely* header, which is precisely the case this exists for, so
                // requiring a line break after it would fail on the one hit that needs it most.
                . '(?:\v+|\z)'
                // The label of the content section, whether or not its text starts on the next
                // line - the file provider writes "Inhalt: <text>" on one line, the page providers
                // write "Content:" and then break.
                . '(?:(?:Content|Inhalt):[ \t]*(?:\v+|\z)?)?/u',
            '',
            $chunk,
            1,
        );

        return trim($stripped ?? $chunk);
    }

    /**
     * @return list<string> the current user's role ids as strings, matching how the harvester writes
     *                      them into the payload
     */
    private function currentUserRoles(): array
    {
        return array_values(array_map(
            'strval',
            $this->dic->rbac()->review()->assignedRoles($this->dic->user()->getId()),
        ));
    }

    /**
     * The configured embedding model's id - also when an earlier version saved it as
     * `"<Platform>: <model id>"`.
     */
    private function embeddingModel(): string
    {
        return ModelId::normalize($this->settings->get('embeddings_model', ''));
    }

    /**
     * The provider does not report how many tokens an embedding call consumed, so the same
     * conservative estimate the DataHarvester uses is recorded here, under the *calling* plugin's
     * name - otherwise every search a consumer makes would show up as AiConnect's own usage.
     */
    private function recordEmbeddingUsage(PluginIdentity $identity, string $model, string $query): void
    {
        $handler = new TokenUsageHandler();
        $tokens = $handler->estimateEmbeddingTokensForText($query);

        $handler->saveTokenUsage(
            new DateTimeImmutable(),
            $identity,
            $model,
            $this->dic->user()->getId(),
            $tokens,
            0,
            $tokens,
            'Embedding',
        );
    }

    private function client(): QdrantClient
    {
        return $this->client ??= new QdrantClient(
            (string) $this->settings->get('store_host', ''),
            Secrets::storeApiKey(),
            self::STORE_TIMEOUT_SECONDS,
        );
    }

    private function sparseVectorizer(): TrigramSparseVectorizer
    {
        return $this->sparse_vectorizer ??= new TrigramSparseVectorizer();
    }

    private function vectorCache(): QueryVectorCache
    {
        return $this->vector_cache ??= new QueryVectorCache(
            $this->dic['global_cache'],
            $this->dic->refinery(),
        );
    }
}
