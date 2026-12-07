<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * The plugin's ILIAS event listener: what happens to the index when somebody creates, changes,
 * moves or deletes a repository object.
 *
 * ## The rule this class exists to enforce
 *
 * **Nothing is embedded in a web request.** Indexing an object means loading its content - parsing
 * a PDF, reading three hundred wiki pages - then one HTTP call to the embedding model, which the
 * rate limiter may make wait, then one to Qdrant. Doing that while somebody waits for a page would
 * put the plugin's slowest dependency in the critical path of creating an object, and would make a
 * revoked API key look like ILIAS being broken. So an event may do exactly two things: write a
 * reference on the queue (`IndexQueue`), and take one out of the index (`IndexRemover`).
 *
 * ## Why the work is buffered until the end of the request
 *
 * ILIAS raises these events **per object, not per action**. Deleting a course raises one `toTrash`
 * for every reference below it, copying one raises one `cloneObject` per object, and a large course
 * is a few hundred of each in a single request. Handling them one at a time would mean a few
 * hundred Qdrant requests; collected and flushed once, it is one. The buffer is a set of integers,
 * so it costs nothing to hold.
 *
 * The flush is registered with `register_shutdown_function()`, which means it runs after ILIAS has
 * produced its output. A failure there is logged and never reaches the page.
 *
 * ## What the events do *not* do
 *
 * They do not decide that anything changed. `DataHarvesterService` compares source hashes and is
 * the only thing that knows; a queued object whose hash is unchanged is skipped like any other.
 * And they are not required: the full harvester run finds every change on its own, which is why
 * losing an event, running with the listener switched off, or deleting an object while the plugin
 * was inactive all cost latency and nothing else.
 */
final class RepositoryEventHandler
{
    private static ?self $instance = null;

    /** @var array<int, true> references to put on the queue */
    private array $reindex = [];

    /** @var array<int, true> references whose subtree has moved and has to follow */
    private array $subtree_roots = [];

    /** @var array<int, true> references to take out of the index now */
    private array $remove = [];

    /** @var array<int, string> ref id => the event that asked for it, for the queue's reason column */
    private array $reasons = [];

    private bool $flush_registered = false;
    private bool $flushed = false;

    private function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly \ilLogger $logger,
    ) {}

    /**
     * One handler per request.
     *
     * The plugin object itself is not a safe place to keep the buffer: ILIAS builds plugin objects
     * through its component factory and a listener must not depend on getting the same instance
     * twice. A half-emptied buffer in a second instance would mean deletions that are never sent.
     */
    public static function instance(): self
    {
        global $DIC;

        return self::$instance ??= new self($DIC, \ilAiConnectPlugin::getLogger());
    }

    /**
     * The entry point `ilAiConnectPlugin::handleEvent()` calls.
     *
     * @param array<string, mixed> $parameters
     */
    public function handle(string $component, string $event, array $parameters): void
    {
        $interpreted = RepositoryEventInterpreter::interpret($component, $event, $parameters);

        if ($interpreted === null) {
            return;
        }

        $ref_id = $interpreted->ref_id;
        $this->reasons[$ref_id] = $interpreted->reason;

        match ($interpreted->action) {
            IndexAction::Reindex => $this->reindex[$ref_id] = true,
            IndexAction::ReindexSubtree => $this->subtree_roots[$ref_id] = true,
            IndexAction::Remove => $this->remove[$ref_id] = true,
        };

        $this->registerFlush();
    }

    /**
     * Carries out everything the request's events asked for.
     *
     * Public because the flush has to be callable from the shutdown function and because a test
     * wants to run it without ending a request; it is not part of the plugin's API.
     */
    public function flush(): void
    {
        if ($this->flushed) {
            return;
        }

        $this->flushed = true;

        try {
            $this->removeQueued();
            $this->enqueueQueued();
        } catch (\Throwable $e) {
            // A listener may never let anything escape: this runs inside the request that created
            // or deleted the object, and an exception here would turn a working ILIAS action into
            // an error page. Everything this class does is also done by the full harvester run.
            $this->logger->error(
                'AiConnect events: could not update the index after a repository change ('
                . $e->getMessage() . '). The next harvester run will pick it up.',
            );
        }
    }

    private function removeQueued(): void
    {
        $ref_ids = array_keys($this->remove);

        if ($ref_ids === []) {
            return;
        }

        (new IndexRemover($this->dic->database(), $this->logger))->remove($ref_ids);

        // A removed object has no business on the queue: it was put there by an earlier event in
        // this same request (created and deleted again, moved and then thrown away), and indexing
        // it would write back exactly what was just deleted.
        $this->queue()->forget($ref_ids);
    }

    private function enqueueQueued(): void
    {
        $by_reason = [];

        foreach (array_keys($this->reindex) as $ref_id) {
            if (isset($this->remove[$ref_id])) {
                continue;
            }

            $by_reason[$this->reasons[$ref_id] ?? 'event'][] = $ref_id;
        }

        foreach ($this->expandedSubtrees() as $ref_id) {
            if (isset($this->remove[$ref_id]) || isset($this->reindex[$ref_id])) {
                continue;
            }

            $by_reason['moveTree'][] = $ref_id;
        }

        if ($by_reason === []) {
            return;
        }

        $types = (new HarvestableTypes(\ilAiConnectPlugin::getSettings()))->selected();
        $queue = $this->queue();
        $queued = 0;

        foreach ($by_reason as $reason => $ref_ids) {
            $queued += $queue->enqueue($ref_ids, $types, (string) $reason);
        }

        if ($queued > 0) {
            $this->logger->debug(sprintf('AiConnect events: queued %d object(s) for re-indexing.', $queued));
        }
    }

    /**
     * The moved objects, plus everything underneath them.
     *
     * A move does not change one object's text by a single character, and it changes every
     * descendant's **source hash**, because the repository path is part of it (milestone C,
     * decision 6) and appears in the indexed text as the `Location:` line. Moving a course
     * therefore re-indexes the course.
     *
     * Above `Config::EVENT_MAX_SUBTREE_SIZE` the subtree is left to the full harvester run, which
     * finds exactly the same objects changed - being a few minutes earlier is not worth writing
     * thousands of rows inside the request that moved it.
     *
     * @return list<int>
     */
    private function expandedSubtrees(): array
    {
        if ($this->subtree_roots === []) {
            return [];
        }

        $expanded = [];

        foreach (array_keys($this->subtree_roots) as $root) {
            $expanded[$root] = true;

            try {
                $subtree = $this->dic->repositoryTree()->getSubTreeIds($root);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'AiConnect events: could not read the subtree of moved object %d (%s); leaving '
                    . 'its children to the next harvester run.',
                    $root,
                    $e->getMessage(),
                ));

                continue;
            }

            if (\count($subtree) > Config::EVENT_MAX_SUBTREE_SIZE) {
                $this->logger->info(sprintf(
                    'AiConnect events: object %d was moved with %d objects below it, which is more '
                    . 'than the %d this listener queues; the next full harvester run will re-index '
                    . 'them.',
                    $root,
                    \count($subtree),
                    Config::EVENT_MAX_SUBTREE_SIZE,
                ));

                continue;
            }

            foreach ($subtree as $child) {
                $expanded[(int) $child] = true;
            }
        }

        return array_keys($expanded);
    }

    private function queue(): IndexQueue
    {
        return new IndexQueue($this->dic->database());
    }

    private function registerFlush(): void
    {
        if ($this->flush_registered) {
            return;
        }

        $this->flush_registered = true;

        register_shutdown_function(function (): void {
            $this->flush();
        });
    }
}
