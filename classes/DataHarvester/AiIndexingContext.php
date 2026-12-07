<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use AiConnect\Config\Secrets;
use AiConnect\Platform\ModelId;
use AiConnect\PlatformFactory;
use AiConnect\Store\HybridQdrantStore;
use AiConnect\Store\QdrantClient;
use AiConnect\UnknownPlatformException;
use ilAiConnectPlugin;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\Component\HttpClient\CurlHttpClient;

/**
 * Everything one indexing run needs to know: which platform embeds, which collection receives, and
 * how the text is cut up on the way there.
 *
 * The store handed out here is AiConnect's own HybridQdrantStore rather than the Symfony AI Qdrant
 * bridge. The bridge cannot express a collection with a named dense vector next to a sparse one,
 * which is what hybrid retrieval needs - see that class for the detail. Everything above this
 * (DataHarvesterService, and the chatbot's similarity-search tool) keeps talking to
 * Symfony\AI\Store\StoreInterface and did not have to change.
 */
class AiIndexingContext
{
    private \ilSetting $settings;
    private Platform $platform;
    private string $model_name;
    private ?string $store_host = null;
    private ?string $store_api_key = null;
    private ?Vectorizer $vectorizer = null;
    private ?HybridQdrantStore $store = null;
    private ?CurlHttpClient $http_client = null;

    /**
     * @throws UnknownPlatformException
     */
    public function __construct(
        private readonly string $collection_name,
        private readonly int $documents_per_batch,
        private readonly int $dimensions,
        private readonly int $chunk_size,
        private readonly int $overlap,
    ) {
        $this->settings = ilAiConnectPlugin::getSettings();

        $this->store_host = (string) $this->settings->get('store_host', '');
        $this->store_api_key = Secrets::storeApiKey();

        // An earlier version saved "<Platform>: <model id>"; ModelId reads either.
        $this->model_name = ModelId::normalize($this->settings->get('embeddings_model', ''));

        $aiconnect_factory = new PlatformFactory($this->settings);
        $this->platform = $aiconnect_factory->getEmbeddingPlatform();
    }

    public function getVectorizer(): Vectorizer
    {
        if ($this->vectorizer === null) {
            $this->vectorizer = new Vectorizer($this->platform, $this->model_name);
        }

        return $this->vectorizer;
    }

    public function getStore(): ?HybridQdrantStore
    {
        if (!$this->store_host || !$this->store_api_key) {
            return null;
        }

        if ($this->store === null) {
            $this->store = $this->buildStore();
            $this->store->setup();
        }

        return $this->store;
    }

    /**
     * The store without the setup() call getStore() makes.
     *
     * The administration's "recreate collection" action needs exactly this: setup() deliberately
     * leaves an existing collection alone, so asking for the store the normal way would report the
     * outdated schema and change nothing, which is the opposite of what that action is for.
     */
    public function buildStore(): ?HybridQdrantStore
    {
        if (!$this->store_host || !$this->store_api_key) {
            return null;
        }

        return new HybridQdrantStore(
            new QdrantClient(
                $this->store_host,
                $this->store_api_key,
                Config::STORE_WRITE_TIMEOUT_SECONDS,
                $this->getHttpClient(),
            ),
            $this->collection_name,
            $this->dimensions,
        );
    }

    /**
     * The store for work that only **deletes**, built without an embedding platform.
     *
     * The event listener needs exactly this. An ordinary AiIndexingContext cannot be constructed
     * without a configured, known embedding platform - its constructor resolves one - and a
     * deletion must not depend on that: an installation whose API key was revoked, or whose
     * embedding model was renamed, still has to be able to take a deleted object out of the
     * collection. Nothing here embeds anything, so the platform is not missed.
     *
     * No `setup()` either, for the same reason `buildStore()` skips it: a delete against a
     * collection that does not exist should fail and be logged, not silently create one.
     *
     * @return HybridQdrantStore|null null when the store is not configured at all, which is the
     *                                normal state of an installation that does not use the index
     */
    public static function deleteOnlyStore(float $timeout = Config::EVENT_DELETE_TIMEOUT_SECONDS): ?HybridQdrantStore
    {
        $settings = ilAiConnectPlugin::getSettings();

        $host = (string) $settings->get('store_host', '');
        $api_key = Secrets::storeApiKey();

        if ($host === '' || $api_key === '') {
            return null;
        }

        return new HybridQdrantStore(
            new QdrantClient($host, $api_key, $timeout, new CurlHttpClient()),
            Config::COLLECTION_NAME,
            Config::EMBEDDING_DIMENSIONS,
        );
    }

    public function deleteByRefId(int $ref_id): void
    {
        $this->getStore()?->deleteByRefId($ref_id);
    }

    /**
     * @param list<int> $ref_ids
     */
    public function deleteByRefIds(array $ref_ids): void
    {
        $this->getStore()?->deleteByRefIds($ref_ids);
    }

    /**
     * @param list<string> $document_ids
     */
    public function deleteByDocumentIds(array $document_ids): void
    {
        $this->getStore()?->deleteByDocumentIds($document_ids);
    }

    public function getCollectionName(): string
    {
        return $this->collection_name;
    }

    public function getDimensions(): int
    {
        return $this->dimensions;
    }

    /**
     * Number of documents accumulated in memory before being flushed to the vectorizer/store in
     * one go. Not to be confused with the "chunk size" of TextSplitTransformer (see getChunkSize()),
     * which splits a *single* document's text into smaller pieces.
     */
    public function getDocumentsPerBatch(): int
    {
        return $this->documents_per_batch;
    }

    public function getChunkSize(): int
    {
        return $this->chunk_size;
    }

    public function getOverlap(): int
    {
        return $this->overlap;
    }

    public function getHttpClient(): CurlHttpClient
    {
        if ($this->http_client === null) {
            $this->http_client = new CurlHttpClient();
        }
        return $this->http_client;
    }

    public function getModelName(): string
    {
        return $this->model_name;
    }
}
