<?php

declare(strict_types=1);

/**
 * One repository object that an ILIAS event says has changed, waiting to be re-indexed.
 *
 * The table is a **work list, not a record of anything**. A row means "look at this ref id soon";
 * it carries no hash, no content and no claim about what is in the collection. Losing the whole
 * table costs nothing but latency, because the full harvester run still finds every change on its
 * own - which is exactly why the queue may be written from an ordinary web request while the
 * indexing itself may not.
 *
 * ## Why `ref_id` is the primary key
 *
 * The same object is changed several times between two queue runs - a page saved three times, an
 * object created and then moved - and each of those raises its own event. With `ref_id` as the key
 * the third event overwrites the first two instead of queueing the same work three times, and the
 * queue cannot grow past the number of objects in the installation however busy it gets.
 *
 * `enqueued_at` is therefore the time of the **most recent** event for that object, not the first.
 * The queue is worked oldest first, so an object that is being edited continuously keeps moving to
 * the back of the line; on a queue that is longer than one run's budget it would be indexed late.
 * That is acceptable for a work list whose backstop runs anyway, and it is the price of the upsert.
 */
class arIndexQueue extends ActiveRecord
{
    public const string TABLE_NAME = "kpg_aico_index_queue";

    /**
     * The object to look at. The primary key, and deliberately not a surrogate id with a sequence -
     * see the class comment.
     *
     * **Untyped on purpose**, as every ActiveRecord primary key in ILIAS is (compare `arIndexState`
     * ::$id). `arCalledClassCache` answers a static call like `orderBy()` by building a throwaway
     * instance with `new <class>(null)`, and `ActiveRecord::__construct()` assigns that null
     * straight to the primary property. A typed `int` property rejects it with "Cannot assign null
     * to property arIndexQueue::$ref_id of type int" - a TypeError in the middle of every read of
     * the queue, which is exactly how this was found.
     *
     * @var int
     *
     * @con_is_primary true
     * @con_sequence   false
     * @con_is_unique  true
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     4
     */
    protected $ref_id = 0;

    /**
     * Which event put it here, for the log and for reading the table over somebody's shoulder.
     * Nothing decides anything on it.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     64
     */
    protected string $reason = '';

    /**
     * Unix time of the event, as an integer rather than a date: the queue is ordered by it on every
     * run, and an integer compares the same on every database and in every time zone.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     8
     */
    protected int $enqueued_at = 0;

    public static function returnDbTableName(): string
    {
        return self::TABLE_NAME;
    }

    public function getRefId(): int
    {
        // Cast rather than trust: the property is untyped (see above) and ilDB hands integer
        // columns back as strings.
        return (int) $this->ref_id;
    }

    public function setRefId(int $ref_id): arIndexQueue
    {
        $this->ref_id = $ref_id;
        return $this;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setReason(string $reason): arIndexQueue
    {
        $this->reason = $reason;
        return $this;
    }

    public function getEnqueuedAt(): int
    {
        return (int) $this->enqueued_at;
    }

    public function setEnqueuedAt(int $enqueued_at): arIndexQueue
    {
        $this->enqueued_at = $enqueued_at;
        return $this;
    }
}
