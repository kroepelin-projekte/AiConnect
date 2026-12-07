<?php

declare(strict_types=1);

namespace AiConnect\Search;

use ILIAS\Cache\Container\BaseRequest;
use ILIAS\Cache\Container\Container;
use ILIAS\Cache\Services;
use ILIAS\Refinery\Factory as Refinery;

/**
 * Caches the embedding vector of a search query so that the same phrase is not paid for twice.
 *
 * Search-as-you-type makes queries very repetitive - across users a handful of phrases dominate,
 * and a single user pressing backspace walks back through phrases they just sent. Every cache hit
 * saves one HTTP round trip to the embedding provider and the tokens it would have cost.
 *
 * The container is requested *without* forcing it, so whether this caches anything at all remains
 * the administrator's decision in the ILIAS cache configuration. With no shared adaptor configured
 * the container is a void one: every lookup misses, every store is discarded, and the search simply
 * embeds again. Nothing here may therefore be load-bearing.
 *
 * The vector is stored as a JSON string rather than as an array, because the cache container packs
 * arrays element by element and unpacks them with one regular expression per element - a thousand
 * of those on every lookup, to rebuild a list we can decode in one call.
 *
 * The cache key includes the model name: vectors of different embedding models are not comparable,
 * so switching the model must not be able to hand back a vector from the previous one.
 */
final class QueryVectorCache
{
    private const string CONTAINER_KEY = 'aiconnect_query_vectors';

    // Long enough to cover one person's typing session and a burst of the same query across users,
    // short enough that a model change cannot keep returning incomparable vectors for long.
    private const int TTL_SECONDS = 900;

    private readonly Container $container;

    public function __construct(
        Services $cache_service,
        private readonly Refinery $refinery,
    ) {
        $this->container = $cache_service->get(new BaseRequest(self::CONTAINER_KEY));
    }

    /**
     * @return list<float>|null null on a miss, including when caching is switched off
     */
    public function get(string $model, string $query): ?array
    {
        $cached = $this->container->get(
            $this->key($model, $query),
            $this->refinery->kindlyTo()->string(),
        );

        if (!is_string($cached) || $cached === '') {
            return null;
        }

        $vector = json_decode($cached, true);

        return is_array($vector) && $vector !== []
            ? array_values(array_map('floatval', $vector))
            : null;
    }

    /**
     * @param list<float> $vector
     */
    public function set(string $model, string $query, array $vector): void
    {
        if ($vector === []) {
            return;
        }

        $encoded = json_encode($vector);
        if ($encoded === false) {
            return;
        }

        $this->container->set($this->key($model, $query), $encoded, self::TTL_SECONDS);
    }

    private function key(string $model, string $query): string
    {
        return hash('sha256', $model . "\0" . $query);
    }
}
