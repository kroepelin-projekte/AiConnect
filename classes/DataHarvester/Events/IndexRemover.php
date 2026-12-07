<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use arIndexState;

/**
 * Takes objects out of the index immediately: their points, and the rows that record them.
 *
 * This is the half of the event handling that does **not** go through the queue. Deleting is the
 * one thing that is both cheap enough to do in a request - one filtered Qdrant delete for any
 * number of references, no embedding, no content loaded - and worth not waiting for: until it
 * happens, every search pays the over-fetch cost of scoring points whose object is gone.
 *
 * ## The two orders that matter
 *
 * **Points before rows.** If the store cannot be reached, the `arIndexState` rows stay exactly
 * where they are, so `sweepOrphans()` finds the same objects on the next harvester run and tries
 * again. Deleting the rows first and then failing would make the points invisible to the sweep as
 * well, which is the one way to turn a tidy-up into a permanent leak - the same reasoning as in
 * `DataHarvesterService::sweepOrphans()`.
 *
 * **Rows before the store call, as a filter.** References with no row have nothing in the
 * collection, so asking the store to delete them would be an HTTP request that deletes nothing.
 * Most deletions in ILIAS are of objects this plugin never indexed, so this is not a micro
 * optimisation: it is what keeps the ordinary case at one SQL query and no network at all.
 *
 * The exception is points whose bookkeeping row was thrown away without them - what the
 * administration's *Index-Tabelle leeren* does. Those are invisible here, as they are to the sweep;
 * `tests/Manual/content_provider.php orphans` is the diagnostic for that case.
 */
final class IndexRemover
{
    /** How many reference ids go into a single delete request, as in the orphan sweep. */
    private const int CHUNK_SIZE = 500;

    public function __construct(
        private readonly \ilDBInterface $db,
        private readonly \ilLogger $logger,
    ) {}

    /**
     * @param list<int> $ref_ids
     *
     * @return int how many objects actually left the index
     */
    public function remove(array $ref_ids): int
    {
        $indexed = $this->indexedOf($ref_ids);

        if ($indexed === []) {
            return 0;
        }

        $store = null;

        try {
            $store = AiIndexingContext::deleteOnlyStore();
        } catch (\Throwable $e) {
            $this->logger->warning(
                'AiConnect events: could not build the vector store to remove deleted objects, '
                . 'leaving them to the orphan sweep: ' . $e->getMessage(),
            );
        }

        if ($store === null) {
            // Not configured, or not reachable as an object. Either way the index rows stay and the
            // sweep will find them; saying so once at debug level is enough.
            $this->logger->debug(
                'AiConnect events: no vector store configured, leaving ' . \count($indexed)
                . ' deleted object(s) to the orphan sweep.',
            );

            return 0;
        }

        try {
            foreach (array_chunk($indexed, self::CHUNK_SIZE) as $chunk) {
                $store->deleteByRefIds($chunk);
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect events: could not remove %d deleted object(s) from the collection, '
                . 'leaving the index state rows in place so the orphan sweep tries again: %s',
                \count($indexed),
                $e->getMessage(),
            ));

            return 0;
        }

        $this->db->manipulate(
            'DELETE FROM ' . arIndexState::TABLE_NAME
            . ' WHERE ' . $this->db->in('ref_id', $indexed, false, 'integer'),
        );

        $this->logger->info(sprintf(
            'AiConnect events: removed %d object(s) from the index: %s',
            \count($indexed),
            implode(', ', \array_slice($indexed, 0, 50)) . (\count($indexed) > 50 ? ' …' : ''),
        ));

        return \count($indexed);
    }

    /**
     * Which of these references this plugin has actually written points for.
     *
     * @param list<int> $ref_ids
     *
     * @return list<int>
     */
    private function indexedOf(array $ref_ids): array
    {
        $ref_ids = array_values(array_unique(array_filter($ref_ids, static fn(int $id): bool => $id > 0)));

        if ($ref_ids === []) {
            return [];
        }

        $set = $this->db->query(
            'SELECT DISTINCT ref_id FROM ' . arIndexState::TABLE_NAME
            . ' WHERE ' . $this->db->in('ref_id', $ref_ids, false, 'integer'),
        );

        $indexed = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $indexed[] = (int) $row['ref_id'];
        }

        return $indexed;
    }
}
