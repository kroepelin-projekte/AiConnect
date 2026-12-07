<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use arIndexQueue;

/**
 * The work list between the ILIAS events and the harvester: the objects an event says may have
 * changed, waiting for the queue cron job to look at them.
 *
 * ## The one invariant
 *
 * **Everything in the queue is something the harvester can actually process.** A row for an object
 * of a type that is not harvested would never be yielded by `fetchObjects()`, so the queue run
 * would never report it as visited and the row would never be deleted - a leak that grows with
 * every role, mail folder and administration node somebody edits. `enqueue()` therefore asks the
 * database what these references are before writing any of them, and drops the rest.
 *
 * That check costs one query per request that changed something, and it also throws away references
 * that no longer exist or are already in the trash.
 */
final class IndexQueue
{
    public function __construct(
        private readonly \ilDBInterface $db,
    ) {}

    /**
     * Puts references on the queue, keeping only those the harvester would walk.
     *
     * @param list<int>    $ref_ids
     * @param list<string> $harvested_types the administrator's selection, from `HarvestableTypes`
     *
     * @return int how many were actually queued
     */
    public function enqueue(array $ref_ids, array $harvested_types, string $reason): int
    {
        $ref_ids = array_values(array_unique(array_filter($ref_ids, static fn(int $id): bool => $id > 0)));

        if ($ref_ids === [] || $harvested_types === []) {
            return 0;
        }

        $queueable = $this->harvestableOf($ref_ids, $harvested_types);
        $now = time();

        foreach ($queueable as $ref_id) {
            // An upsert rather than a select-then-insert: a single request can raise several events
            // for the same object, and a copied course raises one per object. `ilDB::replace()` is
            // the only upsert ILIAS offers, and writing this through ActiveRecord would mean one
            // SELECT and one INSERT per reference in a user's request.
            $this->db->replace(
                arIndexQueue::TABLE_NAME,
                ['ref_id' => ['integer', $ref_id]],
                [
                    'reason' => ['text', substr($reason, 0, 64)],
                    'enqueued_at' => ['integer', $now],
                ],
            );
        }

        return \count($queueable);
    }

    /**
     * The oldest entries, as reference ids.
     *
     * @return list<int>
     */
    public function take(int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $ref_ids = [];

        /** @var arIndexQueue $row */
        foreach (arIndexQueue::orderBy('enqueued_at')->limit(0, $limit)->get() as $row) {
            $ref_ids[] = $row->getRefId();
        }

        return $ref_ids;
    }

    /**
     * Takes references off the queue.
     *
     * @param list<int> $ref_ids
     */
    public function forget(array $ref_ids): void
    {
        if ($ref_ids === []) {
            return;
        }

        $this->db->manipulate(
            'DELETE FROM ' . arIndexQueue::TABLE_NAME
            . ' WHERE ' . $this->db->in('ref_id', $ref_ids, false, 'integer'),
        );
    }

    public function size(): int
    {
        $set = $this->db->query('SELECT COUNT(*) AS cnt FROM ' . arIndexQueue::TABLE_NAME);
        $row = $this->db->fetchAssoc($set);

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * Which of these references the harvester would walk: alive, not in the trash, and of a
     * harvested type.
     *
     * @param list<int>    $ref_ids
     * @param list<string> $harvested_types
     *
     * @return list<int>
     */
    private function harvestableOf(array $ref_ids, array $harvested_types): array
    {
        // The same three conditions `DataHarvesterService::fetchObjects()` uses, in the same order,
        // because anything they disagree about is a row that stays in this table for ever.
        $set = $this->db->query(
            'SELECT r.ref_id FROM object_reference AS r'
            . ' JOIN object_data AS d ON d.obj_id = r.obj_id'
            . ' WHERE r.deleted IS NULL'
            . ' AND ' . $this->db->in('r.ref_id', $ref_ids, false, 'integer')
            . ' AND ' . $this->db->in('d.type', $harvested_types, false, 'text'),
        );

        $harvestable = [];
        while ($row = $this->db->fetchAssoc($set)) {
            $harvestable[] = (int) $row['ref_id'];
        }

        return $harvestable;
    }
}
