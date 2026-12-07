<?php

declare(strict_types=1);

namespace AiConnect\Search;

use AiConnect\PluginIdentity;

/**
 * Read access to the vector store AiConnect maintains.
 *
 * This is the whole contract other plugins may rely on. It exists because AiConnect owns the
 * store's *configuration and data* - the endpoint, the API key, the embedding model, the collection
 * and its payload format - so reimplementing a query against it elsewhere would duplicate
 * configuration and couple the other plugin to an undocumented storage format. Anything a consumer
 * needs beyond this interface it is expected to implement itself.
 *
 * Implementations run the search as the ILIAS user of the current request and return only objects
 * that user may read.
 */
interface VectorSearchInterface
{
    /**
     * Whether a search can be attempted at all: the store is switched on and every setting it needs
     * is present. False means the consumer should hide its search entirely rather than show an
     * error - nothing is misconfigured from the user's point of view, the feature simply is not set
     * up on this installation.
     *
     * A true here is no promise that the store is reachable; that can only be found out by asking.
     */
    public function isAvailable(): bool;

    /**
     * The ILIAS object types that currently have indexed content, sorted alphabetically.
     *
     * Answers "what can be found at all", which is not the same as "what types exist in ILIAS": the
     * harvester indexes a subset, and that subset grows as content providers are added. A consumer
     * that offers a type filter should build it from this rather than from ilObjectDefinition, so it
     * never offers a type that cannot produce a single hit.
     *
     * No counts are returned, deliberately. The store counts *chunks*, and an object is indexed as
     * many chunks - eighty chunks for two files, on the collection this was measured against. A
     * number like that next to a type name reads as a number of objects and would simply be wrong.
     *
     * @return list<string> empty when the store is unreachable or holds nothing; never an exception,
     *                      because a type filter is a convenience and must not break a screen
     */
    public function getIndexedObjectTypes(): array;

    /**
     * Runs one search and returns the matching objects, best match first.
     *
     * @param PluginIdentity $identity the calling plugin, used to attribute the embedding tokens
     *                                 this search spends in AiConnect's usage statistics
     *
     * @return list<VectorSearchHit> at most $request->limit entries; empty when the query is blank,
     *                               when nothing passed $request->min_score, or when the user may
     *                               read none of the matches
     *
     * @throws VectorSearchException when the embedding or the store request failed
     */
    public function search(PluginIdentity $identity, VectorSearchRequest $request): array;
}
