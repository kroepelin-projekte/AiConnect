<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * One ILIAS event, reduced to the only two things the index cares about: which reference, and what
 * to do with it.
 */
final class IndexEvent
{
    public function __construct(
        public readonly IndexAction $action,
        public readonly int $ref_id,
        /** The ILIAS event name, carried along for the queue's `reason` column and for the log. */
        public readonly string $reason,
    ) {}
}
