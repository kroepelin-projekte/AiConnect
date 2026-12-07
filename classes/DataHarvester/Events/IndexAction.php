<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * What an ILIAS event asks the index to do.
 *
 * Three cases and no more, because only two things can be done cheaply enough to do them while a
 * user waits: forget an object, and write down that it should be looked at. Embedding is not on
 * this list and must not be - see `RepositoryEventHandler`.
 */
enum IndexAction: string
{
    /** The object may have changed: put it on the queue, index it in the queue cron job. */
    case Reindex = 'reindex';

    /**
     * The object and everything below it may have changed, because its **path** changed and the
     * path is part of every descendant's source hash.
     */
    case ReindexSubtree = 'reindex_subtree';

    /** The object has to leave the collection now. */
    case Remove = 'remove';
}
