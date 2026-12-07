<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use AiConnect\PluginIdentity;
use AiConnect\Usage\TokenUsageHandler;
use arIndexState;
use DateTimeImmutable;
use Generator;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use ilLogger;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Document\Transformer\TextSplitTransformer;
use Symfony\AI\Store\Indexer\DocumentIndexer;
use Symfony\AI\Store\Indexer\DocumentProcessor;
use Symfony\Component\Uid\Uuid;

final class DataHarvesterService
{
    public const string UUID_NAMESPACE = '2b7f7f1d-3c4b-4f14-9a2b-2d6f0d1f9c6a';

    /** How many ref ids the sweep puts into a single delete request. */
    private const int SWEEP_CHUNK_SIZE = 500;
    private ilLogger $logger;
    private TokenUsageHandler $tokenUsageHandler;
    private Container $dic;

    private HarvestableTypes $harvestable_types;

    public function __construct(
        private ContentProviderResolver $resolver,
        private AiIndexingContext $ai,
        ?HarvestableTypes $harvestable_types = null,
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->logger = ilAiConnectPlugin::getLogger();
        $this->tokenUsageHandler = new TokenUsageHandler();
        $this->harvestable_types = $harvestable_types ?? new HarvestableTypes(ilAiConnectPlugin::getSettings());
    }

    /**
     * @param list<int>|null $only_ref_ids the objects to look at, or null for every object of every
     *                                     harvested type. The queue cron job passes the references
     *                                     an ILIAS event put on the work list; everything else about
     *                                     the run - the hashes, the batching, the sub-documents - is
     *                                     deliberately identical, because this is the delicate part
     *                                     of the plugin and it may exist only once.
     * @param bool           $sweep        whether to remove what the main loop can no longer reach.
     *                                     A restricted run must not: `sweepOrphans()` reasons about
     *                                     the whole index, and it is the full run's job.
     *
     * @return array{processed:int,indexed:int,skipped:int,failed:int,swept:int,stopped:bool,stop_reason:?string,visited_ref_ids:list<int>}
     */
    public function run(int $max_indexed_per_run = 500, ?array $only_ref_ids = null, bool $sweep = true): array
    {
        $stats = [
            'processed' => 0,
            'indexed' => 0,
            'skipped' => 0,
            'failed' => 0,
            'swept' => 0,
            'stopped' => false,
            'stop_reason' => null,
            // Which objects the run actually reached, so a caller working from a queue knows what
            // it may take off it. Filled only for a restricted run: on a full run this would be
            // every reference in the installation, held in memory for nobody to read.
            'visited_ref_ids' => [],
        ];

        $batch = [];

        /**
         * Objects whose parts are sitting in $batch, waiting for their source hash.
         *
         * The hash may only be written once those parts have actually reached the store - see
         * rememberPendingSourceHashes().
         *
         * @var array<int, string> ref id => source hash
         */
        $pending_source_hashes = [];

        foreach ($this->fetchObjects($only_ref_ids) as $rec) {
            if ($stats['indexed'] >= $max_indexed_per_run) {
                $stats['stopped'] = true;
                $stats['stop_reason'] = 'max_indexed_per_run';
                break;
            }

            if ($this->isMemoryPressureHigh()) {
                // Flush whatever we already have before stopping, then bail out rather than
                // risking a fatal "Allowed memory size exhausted" crash mid-run. The
                // content-hash-based skip logic means the next cron run resumes cleanly.
                if ($batch !== []) {
                    $indexed_now = $this->flushBatchToVectorStore($batch);
                    $stats['indexed'] += $indexed_now;
                    $this->rememberPendingSourceHashes($pending_source_hashes);
                    $this->freeBatchMemory($batch);
                }

                $this->logger->warning(sprintf(
                    'AiConnect DataHarvester: stopping run early, memory usage reached the %d%% safety threshold (memory_get_usage=%d bytes).',
                    Config::MEMORY_GUARD_THRESHOLD_PERCENT,
                    memory_get_usage(true),
                ));

                $stats['stopped'] = true;
                $stats['stop_reason'] = 'memory_guard';
                break;
            }

            $stats['processed']++;

            $ref_id = $rec['ref_id'];

            // Before anything that can fail. "Visited" means the run got as far as this object, not
            // that indexing it worked - a caller taking it off a work list on the strength of this
            // is right to: an object that failed here fails again in three minutes, and the full
            // run is what should retry it, not a queue that keeps handing back the same poison.
            if ($only_ref_ids !== null) {
                $stats['visited_ref_ids'][] = $ref_id;
            }

            $obj_id = $rec['obj_id'];
            $obj_type = $rec['type'];

            // Objects that have to *leave* the index no longer appear here at all: fetchObjects()
            // skips the trash, and everything that has to be removed - trashed, purged, or of a
            // type that is no longer harvested - is handled together by sweepOrphans() below.
            //
            // An *offline* object is deliberately not among them. An author or administrator can
            // open one and wants to find it; everyone else is stopped by
            // ilAccess::checkAccess('read', ...), which ILIAS answers false for an offline object
            // unless the user has write permission - centrally, in doActivationCheck(), not per
            // type. Both consumers of this collection run that check per hit. The flag travels
            // along as a payload field instead, so a consumer can label such a row.

            try {
                $provider = $this->resolver->resolve($obj_type);

                /** @var array<string, arIndexState> $states every part of this object we know of */
                $states = [];
                foreach (arIndexState::where(['ref_id' => $ref_id])->get() as $state) {
                    $states[$state->getSubId()] = $state;
                }

                $precomputed_hash = $provider->getSourceHash($ref_id);

                // The cheap way out, and the one that decides how expensive a run is: nothing about
                // this object changed, so it is never loaded and none of its parts are compared.
                //
                // Every row of the object has to carry the hash, not merely the first one the
                // database happened to return. The rows can legitimately disagree for a while: a
                // batch that fills up mid-object is flushed with the new source hash on the parts
                // it carries, while the parts still waiting keep the old one. If the run dies in
                // that window, an object whose agreement was read off one arbitrary row would be
                // skipped for ever with the rest of its parts stale.
                if (
                    $precomputed_hash !== null
                    && $this->sourceHashOfEveryPart($states) === $precomputed_hash
                ) {
                    $stats['skipped']++;
                    continue;
                }

                $parts = $provider instanceof ProvidesSubDocuments
                    ? $provider->loadParts($ref_id)
                    : [$provider->load($ref_id)];

                $seen_sub_ids = [];
                $changed_parts = 0;

                // How many of this object's parts are in the batch and have not reached the store
                // yet. It decides whether the source hash may be written now or has to wait - see
                // below, and rememberPendingSourceHashes().
                $parts_awaiting_flush = 0;

                foreach ($parts as $loaded) {
                    $sub_id = (string) ($loaded->sub_id ?? '');
                    $seen_sub_ids[$sub_id] = true;

                    $state = $states[$sub_id] ?? null;

                    // Unchanged part of a changed object - a wiki page nobody touched while its
                    // neighbour was edited. Its points stay exactly where they are; only the
                    // object's source hash is written below, so the next run can skip the whole
                    // object again.
                    if ($state instanceof arIndexState && $state->getContentHash() === $loaded->content_hash) {
                        continue;
                    }

                    $document_id = $loaded->documentId($obj_id);

                    // The old points and the bookkeeping row go together - see forget(). If the run
                    // dies between here and the flush, the part simply looks new next time; leaving
                    // the row behind would make it look up to date and it would never come back.
                    $this->forget($ref_id, $sub_id, $state?->getExternalDocumentId() ?? $document_id);

                    $batch[] = [
                        'external_document_id' => $document_id,
                        'ref_id' => $ref_id,
                        'obj_id' => $obj_id,
                        'type' => $obj_type,
                        'type_name' => $loaded->type_name,
                        'url' => $loaded->url,
                        'title' => $loaded->title,
                        'description' => $loaded->description,
                        'roles' => $loaded->roles,
                        'path' => $loaded->path,
                        'path_ref_ids' => $loaded->path_ref_ids,
                        'offline' => $loaded->offline,
                        'content' => $loaded->normalized_text,
                        'metadata' => $loaded->metadata ?? [],
                        'content_hash' => $loaded->content_hash,
                        'source_hash' => $precomputed_hash ?? '',
                        'sub_id' => $sub_id,
                        'sub_title' => $loaded->sub_title,
                        'sub_url' => $loaded->sub_url,
                    ];

                    $changed_parts++;
                    $parts_awaiting_flush++;

                    if (\count($batch) >= $this->ai->getDocumentsPerBatch()) {
                        $indexed_now = $this->flushBatchToVectorStore($batch);
                        $stats['indexed'] += $indexed_now;
                        $this->rememberPendingSourceHashes($pending_source_hashes);
                        $this->freeBatchMemory($batch);
                        $parts_awaiting_flush = 0;
                    }
                }

                // Parts that existed last run and do not any more: a deleted wiki page, a term
                // somebody removed. Nothing else would ever take them out - the sweep works on
                // whole objects, and this object is very much alive.
                foreach ($states as $stale_sub_id => $stale_state) {
                    if (isset($seen_sub_ids[$stale_sub_id])) {
                        continue;
                    }

                    $this->forget($ref_id, $stale_sub_id, $stale_state->getExternalDocumentId());
                    $changed_parts++;
                }

                // Every surviving row carries the object's current source hash, including the ones
                // whose own content did not change. Without this the object would be loaded in full
                // on every run for ever after the first edit.
                //
                // But not before the parts it speaks for are in the store. Writing it here used to
                // be the same failure SD9 was about, one step further along: forget() has already
                // deleted the changed part's row, so the hash lands on the *surviving* sibling rows
                // - and if the flush then throws, the next run reads those rows, finds the object
                // unchanged and skips it, with the changed page in no collection and no row. A
                // whole-object document heals itself (forget() left it no row at all, so it looks
                // new); a wiki page does not, and would stay missing until somebody edited it.
                if ($parts_awaiting_flush > 0) {
                    $pending_source_hashes[$ref_id] = $precomputed_hash ?? '';
                } else {
                    $this->rememberSourceHash($ref_id, $precomputed_hash ?? '');
                }

                if ($changed_parts === 0) {
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                $this->logger->error("Error indexing object: {$obj_id} - {$e->getMessage()}");
                $stats['failed']++;
            }
        }

        // Always, even when the run is stopping because it reached `max_indexed_per_run`. What is
        // in this batch has already cost the object its old points - `forget()` ran before the row
        // was added - and its `arIndexState` row is written by the flush and nowhere else. Dropping
        // it therefore means content that is in no collection and recorded in no table.
        //
        // That used to heal itself: an object with no row looks new, so the next run re-indexed it.
        // Since sub-documents it does not, because `rememberSourceHash()` has already told the
        // object it is up to date - and the missing pages would have stayed missing until somebody
        // edited the wiki. Found by counting the rows after the first run: 286 where 305 were due.
        //
        // The overshoot is bounded by `documents_per_batch` and is the cheaper mistake by far.
        if ($batch !== []) {
            $indexed_now = $this->flushBatchToVectorStore($batch);
            $stats['indexed'] += $indexed_now;
        }

        // Last of all, and only now: the objects whose parts were in that batch may be told they
        // are up to date. If the flush above threw, this is never reached, and every one of them
        // looks changed on the next run - which is the whole point.
        $this->rememberPendingSourceHashes($pending_source_hashes);

        if ($sweep) {
            $stats['swept'] = $this->sweepOrphans();
        }

        return $stats;
    }

    /**
     * Removes what the main loop can no longer reach.
     *
     * Three things have to leave the index, and none of them can be handled by the main loop:
     *
     * - an object **purged** from the trash has no `object_reference` row at all, so nothing yields
     *   it and nothing would ever delete its points;
     * - an object **in the trash** could be yielded, but then every run would send a delete request
     *   for every trashed object forever; here it is removed once and then no longer matches;
     * - an object whose **type is no longer harvested**, for the same reason.
     *
     * Left alone they accumulate without bound and consume the over-fetch budget of every search
     * that happens to score them.
     *
     * ## Why this is driven from the index table, not from a scroll of the collection
     *
     * Every point this harvester writes has an `arIndexState` row, so the table is a complete
     * mirror of what was written - and finding the orphans in it is one SQL query rather than
     * paging every payload in the collection over HTTP once an hour. The one case it cannot see is
     * points whose bookkeeping row was thrown away without them, which is what
     * *Index-Tabelle leeren* does; `tests/Manual/content_provider.php orphans` is the diagnostic for
     * that, and a re-harvest replaces those points anyway for every object that still exists.
     *
     * @return int how many objects were swept
     */
    private function sweepOrphans(): int
    {
        $db = $this->dic->database();
        $table = arIndexState::TABLE_NAME;

        $harvested_types = $this->harvestable_types->selected();

        $conditions = [
            'r.ref_id IS NULL',         // purged from the trash: no reference row at all
            'r.deleted IS NOT NULL',    // sitting in the trash
            // A reference that outlived its object. `ilObject::delete()` removes `object_data` and
            // the reference together, so this should not happen - but a delete that fails halfway
            // leaves exactly this, and then the object is invisible to `fetchObjects()` (which
            // joins `object_data`) while still looking alive to the two conditions above. Its
            // points would never be re-written and never removed. Found by producing it.
            'd.obj_id IS NULL',
        ];

        if ($harvested_types !== []) {
            $conditions[] = $db->in('s.type', $harvested_types, true, 'text');
        } else {
            // `ilDB::in()` answers an empty list with a constant - ' 1=2 ' normally, ' 1=1 ' when
            // negated - so a type list that is somehow empty would not mean "sweep nothing", it
            // would mean *sweep the entire index*. Nothing should ever be able to empty it by
            // accident, and if it happens the right response is to leave the index alone and say
            // so. Wiping everything deliberately is what the administration actions are for.
            $this->logger->warning(
                'AiConnect DataHarvester: the list of harvested object types is empty; skipping the '
                . 'type part of the orphan sweep rather than treating every indexed object as '
                . 'orphaned.',
            );
        }

        $set = $db->query(
            "SELECT DISTINCT s.ref_id FROM {$table} AS s"
            . " LEFT JOIN object_reference AS r ON r.ref_id = s.ref_id"
            . " LEFT JOIN object_data AS d ON d.obj_id = r.obj_id"
            . " WHERE " . implode(' OR ', $conditions),
        );

        $ref_ids = [];
        while ($row = $db->fetchAssoc($set)) {
            $ref_ids[] = (int) $row['ref_id'];
        }

        if ($ref_ids === []) {
            return 0;
        }

        try {
            // Chunked so that a first run after a large clean-up does not put ten thousand ids into
            // one request body.
            foreach (array_chunk($ref_ids, self::SWEEP_CHUNK_SIZE) as $chunk) {
                $this->ai->deleteByRefIds($chunk);
            }
        } catch (\Throwable $e) {
            // Leave the bookkeeping alone if the store could not be told. Deleting the rows now
            // would make the points unreachable for the next sweep as well, which is the one way
            // to turn a tidy-up into a permanent leak.
            $this->logger->error(
                'AiConnect DataHarvester: could not sweep orphaned points, leaving the index state '
                . 'rows in place so the next run tries again: ' . $e->getMessage(),
            );

            return 0;
        }

        foreach ($ref_ids as $ref_id) {
            // Every row of the object, not just the first: since sub-documents an object has one
            // row per part, and leaving the others behind would make the object look indexed for
            // ever while none of its points exist.
            foreach (arIndexState::where(['ref_id' => $ref_id])->get() as $index_state) {
                $index_state->delete();
            }
        }

        $this->logger->info(sprintf(
            'AiConnect DataHarvester: swept %d object(s) that are in the trash, have been purged, '
            . 'or are of a type that is no longer harvested: %s',
            \count($ref_ids),
            implode(', ', \array_slice($ref_ids, 0, 50)) . (\count($ref_ids) > 50 ? ' …' : ''),
        ));

        return \count($ref_ids);
    }

    /**
     * Removes an object from the index completely: its points *and* the row that records it was
     * indexed.
     *
     * The two belong together, and keeping them together is the whole point of this method. When
     * only the points were deleted, the leftover `arIndexState` row still held the hash from before
     * - so when the object came back (restored from the trash, switched back online) the harvester
     * compared that hash, found it unchanged, skipped the object, and it stayed missing from the
     * collection until somebody edited it or an administrator truncated the whole table.
     *
     * Deleting the row is always safe: the worst case is that an object is re-indexed once more
     * than strictly necessary.
     */
    private function forget(int $ref_id, string $sub_id, string $document_id): void
    {
        // By document id, not by ref id: an object's other parts have to survive this. The id comes
        // from the stored row where there is one, because that is what the points in the collection
        // were actually written with - a part whose sub id changed shape between two versions would
        // otherwise leave its old points behind for good.
        $this->ai->deleteByDocumentIds([$document_id]);

        $index_state = arIndexState::where(['ref_id' => $ref_id, 'sub_id' => $sub_id])->first();
        if ($index_state instanceof arIndexState) {
            $index_state->delete();
        }
    }

    /**
     * The source hash all of an object's parts agree on, or null if they do not.
     *
     * Null is the honest answer to three different situations and all three mean "load it": the
     * object has never been indexed, or a part was just forgotten and its row is gone, or the rows
     * disagree because a run died between two flushes of the same object. Only unanimity is a
     * reason to skip.
     *
     * @param array<string, arIndexState> $states
     */
    private function sourceHashOfEveryPart(array $states): ?string
    {
        if ($states === []) {
            return null;
        }

        $hash = null;

        foreach ($states as $state) {
            $own = $state->getSourceHash();

            if ($own === '' || ($hash !== null && $own !== $hash)) {
                return null;
            }

            $hash = $own;
        }

        return $hash;
    }

    /**
     * Writes the source hashes that were waiting for their parts to reach the store.
     *
     * Called after a flush and never before one. The map is emptied as it is written, so a later
     * flush in the same run does not write them a second time.
     *
     * @param array<int, string> $pending ref id => source hash
     */
    private function rememberPendingSourceHashes(array &$pending): void
    {
        foreach ($pending as $ref_id => $source_hash) {
            $this->rememberSourceHash($ref_id, $source_hash);
        }

        $pending = [];
    }

    /**
     * Writes the object's current source hash onto every row it has.
     *
     * One statement rather than one store() per row: a wiki has three hundred of them and this runs
     * on every edit to any of its pages.
     */
    private function rememberSourceHash(int $ref_id, string $source_hash): void
    {
        $db = $this->dic->database();

        $db->manipulateF(
            'UPDATE ' . arIndexState::TABLE_NAME . ' SET source_hash = %s WHERE ref_id = %s',
            ['text', 'integer'],
            [$source_hash, $ref_id],
        );
    }

    /**
     * Resets the batch accumulator and asks PHP to collect cyclic garbage (e.g. left over from
     * the HTTP client / SDK objects used during the flush). Cheap insurance against memory
     * creeping up over many batches within one long-running cron process.
     *
     * @param array<int,array<string,mixed>> $batch
     */
    private function freeBatchMemory(array &$batch): void
    {
        $batch = [];
        gc_collect_cycles();
    }

    /**
     * @return bool True once memory usage crosses Config::MEMORY_GUARD_THRESHOLD_PERCENT of
     *              memory_limit. Always false when memory_limit is unlimited (-1) or unparsable.
     */
    private function isMemoryPressureHigh(): bool
    {
        $limit = $this->getMemoryLimitBytes();
        if ($limit <= 0) {
            return false;
        }

        return (memory_get_usage(true) / $limit) * 100 >= Config::MEMORY_GUARD_THRESHOLD_PERCENT;
    }

    private function getMemoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return -1;
        }

        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * Processes and flushes a batch of documents to the vector store.
     *
     * @param array<int,array{external_document_id:string,ref_id:int,obj_id:int,type:string,content:string,metadata:array}> $batch
     *
     * @return int How many documents of the batch actually reached the store. A row with no
     *             text is neither embedded nor recorded, so it is not counted either.
     */
    private function flushBatchToVectorStore(array $batch): int
    {
        $documents = [];
        $estimated_tokens_for_batch = 0;

        /** @var list<array<string, mixed>> $indexed the rows that really went to the store */
        $indexed = [];

        $namespace = Uuid::fromString(self::UUID_NAMESPACE);

        foreach ($batch as $row) {
            if (trim((string) $row['content']) === '') {
                // Nothing to embed, so nothing is written - and therefore nothing may be recorded
                // as written either. A row here would claim points that the collection does not
                // hold, and the next run would compare its content hash, find it unchanged and
                // never look again. Not reachable today (every document carries the object header)
                // and left correct rather than left to be discovered.
                continue;
            }

            $indexed[] = $row;

            $metadata = array_merge(
                (array) ($row['metadata'] ?? []),
                [
                    'ref_id' => (int) $row['ref_id'],
                    'obj_id' => (int) $row['obj_id'],
                    'type' => (string) $row['type'],
                    'type_name' => (string) $row['type_name'],
                    'url' => (string) $row['url'],
                    'title' => (string) $row['title'],
                    'description' => (string) $row['description'],
                    'roles' => array_values(array_unique(array_map('strval', $row['roles'] ?? []))),
                    // Where the object sits. The readable chain is what a result row and the
                    // chatbot show - the tool hands the whole payload to the model, so this is how
                    // it learns that a file lives in "Magazin > Kurs Projektmanagement".
                    'path' => (string) ($row['path'] ?? ''),
                    // The same chain as reference ids, so that restricting a search to a subtree
                    // is a payload filter rather than a new retrieval path.
                    'path_ref_ids' => array_values(array_map('intval', $row['path_ref_ids'] ?? [])),
                    // Offline objects are indexed rather than removed; the access check per hit is
                    // what keeps them away from users who may not see them. This is here so that a
                    // consumer showing a result list to an author can say so.
                    'offline' => (bool) ($row['offline'] ?? false),
                    'external_document_id' => (string) $row['external_document_id'],
                    // Which part of the object this is. Null for an object that is one document,
                    // which is most of them - a consumer reads them as "the page inside the wiki"
                    // and falls back to title/url when they are not there.
                    'sub_id' => $row['sub_id'] === null || $row['sub_id'] === '' ? null : (string) $row['sub_id'],
                    'sub_title' => $row['sub_title'] ?? null,
                    'sub_url' => $row['sub_url'] ?? null,
                ],
            );

            $estimated_tokens_for_batch += $this->tokenUsageHandler->estimateEmbeddingTokensForText((string) $row['content']);

            $doc_key = $row['external_document_id'];
            $uuid = Uuid::v5($namespace, $doc_key);

            $documents[] = new TextDocument(
                id: $uuid->toRfc4122(),
                content: (string) $row['content'],
                metadata: new Metadata($metadata),
            );
        }

        $document_processor = new DocumentProcessor(
            $this->ai->getVectorizer(),
            $this->ai->getStore(),
            [],
            [
                new TextSplitTransformer(
                    chunkSize: $this->ai->getChunkSize(),
                    overlap: $this->ai->getOverlap(),
                ),
                // Order matters: this runs on the chunks, not on the whole document, and its whole
                // point is to reach the chunks the split left without a header.
                new ChunkContextTransformer(),
            ],
        );

        $indexer = new DocumentIndexer($document_processor);

        $indexer->index(
            $documents,
            [
                // Symfony AI Store names this option "chunk_size" too, but here it means the
                // number of TextDocuments processed per indexer batch - unrelated to the *text*
                // chunk_size/overlap of TextSplitTransformer above. Since $documents already only
                // holds getDocumentsPerBatch() items, this doesn't sub-batch any further.
                'chunk_size' => $this->ai->getDocumentsPerBatch(),
                // No 'dimensions' platform option: OpenAI-compatible platforms have been seen to
                // reject it with 400 for every model without Matryoshka support, bge-m3 included,
                // and embedding models return their native size anyway. The collection's vector size has to match that.
            ],
        );

        $this->tokenUsageHandler->saveTokenUsage(
            new DateTimeImmutable(),
            new PluginIdentity('AiConnect'),
            $this->ai->getModelName(),
            $this->dic->user()->getId(),
            $estimated_tokens_for_batch,
            0,
            $estimated_tokens_for_batch,
            'Embedding',
        );

        foreach ($indexed as $row) {
            $sub_id = (string) ($row['sub_id'] ?? '');

            $index_state = arIndexState::where(['ref_id' => $row['ref_id'], 'sub_id' => $sub_id])->first();

            if (!$index_state instanceof arIndexState) {
                $index_state = new arIndexState();
                $index_state->setRefId((int) $row['ref_id']);
                $index_state->setSubId($sub_id);
            }

            $index_state
                ->setObjId((int) $row['obj_id'])
                ->setType((string) $row['type'])
                ->setContentHash((string) $row['content_hash'])
                ->setSourceHash((string) ($row['source_hash'] ?? ''))
                ->setExternalDocumentId((string) $row['external_document_id'])
                ->setLastIndexedAt(date_create()->format('Y-m-d H:i:s'))
                ->store();
        }

        $count = \count($indexed);

        // Drop references to the (potentially large) document/processor objects explicitly
        // rather than waiting for them to go out of scope naturally - some of the Symfony
        // HTTP client / SDK objects involved hold cyclic references that only the garbage
        // collector reclaims, not plain refcounting.
        unset($documents, $document_processor, $indexer);

        return $count;
    }

    /**
     * Fetches objects of specific types from the database and yields them as an associative array.
     *
     * @param list<int>|null $only_ref_ids restricts the walk to these references; null walks every
     *                                     object of every harvested type. The type filter applies
     *                                     either way - a reference from the queue whose type is no
     *                                     longer harvested is not indexed just because somebody
     *                                     edited it.
     *
     * @return Generator<array{obj_id:int,ref_id:int,type:string}>
     */
    private function fetchObjects(?array $only_ref_ids = null): Generator
    {
        global $DIC;
        $db = $DIC->database();

        $types = $this->harvestable_types->selected();

        if ($types === []) {
            // An administrator who unticks every type means "harvest nothing", and `ilDB::in()`
            // would answer an empty list with ' 1=2 ' - correct here, but only by accident. Saying
            // it outright costs one query less and does not depend on that.
            return;
        }

        if ($only_ref_ids === []) {
            // An empty restriction means "these objects", of which there are none - as opposed to
            // null, which means "all of them". `ilDB::in()` would answer it with ' 1=2 ' and get
            // this right by accident; saying it here costs one query less.
            return;
        }

        $in_condition = $db->in('type', $types, false, 'text');

        if ($only_ref_ids !== null) {
            $in_condition .= ' AND ' . $db->in('r.ref_id', $only_ref_ids, false, 'integer');
        }

        // Objects in the trash are left out rather than yielded and then removed: sweepOrphans()
        // takes them together with the ones that have been purged, which this join cannot see at
        // all. Offline objects are yielded and indexed like any other - see the loop in run().
        $query = $db->query(
            "
            SELECT d.obj_id, r.ref_id, d.type
            FROM object_data AS d
            JOIN object_reference AS r
                ON d.obj_id = r.obj_id
            WHERE r.deleted IS NULL AND " . $in_condition,
        );

        while ($rec = $db->fetchAssoc($query)) {
            yield [
                'ref_id' => (int) $rec['ref_id'],
                'obj_id' => (int) $rec['obj_id'],
                'type' => (string) $rec['type'],
            ];
        }
    }
}
