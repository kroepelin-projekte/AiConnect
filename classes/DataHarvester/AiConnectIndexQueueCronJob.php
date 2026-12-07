<?php

declare(strict_types=1);

use AiConnect\DataHarvester\AiIndexingContext;
use AiConnect\DataHarvester\Config;
use AiConnect\DataHarvester\ContentProviderResolver;
use AiConnect\DataHarvester\DataHarvesterService;
use AiConnect\DataHarvester\IndexQueue;
use ILIAS\Cron\CronJob;
use ILIAS\Cron\Job\JobResult;
use ILIAS\Cron\Job\Schedule\JobScheduleType;

/**
 * Indexes the objects ILIAS said had changed, minutes after it said so.
 *
 * The full harvester walks every object of every harvested type and decides by source hash what to
 * do; it is the authority and it is not cheap, which is why it runs hourly at most. This job does
 * the same work for a handful of references - the ones `RepositoryEventHandler` put on the queue
 * when somebody created, edited, moved or restored an object - and can therefore run every few
 * minutes.
 *
 * It is the same code: `DataHarvesterService::run()` with a restriction, not a second indexing
 * path. The only two differences are that it looks at a list instead of the whole repository, and
 * that it does not sweep - the sweep reasons about the whole index and belongs to the full run.
 *
 * ## If this job is never activated
 *
 * Nothing breaks. The queue's primary key is the reference id, so the table cannot grow past one
 * row per object in the installation, and the full harvester run indexes everything in it anyway.
 * The only thing lost is the latency this job exists for.
 */
class AiConnectIndexQueueCronJob extends CronJob
{
    private const string ID = 'aiconnect_index_queue';

    public function getTitle(): string
    {
        return 'AiConnect - DataHarvester (event queue)';
    }

    public function getDescription(): string
    {
        return 'Indexes the objects that ILIAS events reported as created, changed, moved or '
            . 'restored, so that a change reaches the AI search within minutes instead of waiting '
            . 'for the next full harvester run. Needs the DataHarvester job for everything else.';
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function hasAutoActivation(): bool
    {
        return false;
    }

    public function hasFlexibleSchedule(): bool
    {
        return true;
    }

    public function getValidScheduleTypes(): array
    {
        return [
            JobScheduleType::IN_MINUTES,
            JobScheduleType::IN_HOURS,
        ];
    }

    public function getDefaultScheduleType(): JobScheduleType
    {
        return JobScheduleType::IN_MINUTES;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return 5;
    }

    public function run(): JobResult
    {
        global $DIC;

        set_time_limit(600);

        $result = new JobResult();
        $result->setStatus(JobResult::STATUS_NO_ACTION);
        $settings = ilAiConnectPlugin::getSettings();

        try {
            $queue = new IndexQueue($DIC->database());
            $max_indexed_per_run = (int) $settings->get(
                'max_indexed_per_run',
                (string) Config::MAX_INDEXED_PER_RUN_FALLBACK,
            );

            $ref_ids = $queue->take($max_indexed_per_run);

            if ($ref_ids === []) {
                $result->setMessage('queue empty');

                return $result;
            }

            $ai = new AiIndexingContext(
                Config::COLLECTION_NAME,
                (int) $settings->get('documents_per_batch', (string) Config::DOCUMENTS_PER_BATCH_FALLBACK),
                Config::EMBEDDING_DIMENSIONS,
                (int) $settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
                (int) $settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
            );

            // The same guard the full job has, and for the same reason: against a collection that
            // predates the hybrid schema every single write fails, one by one, and the run reports
            // nothing but failures instead of the one sentence that says what to do.
            $store = $ai->getStore();

            if ($store !== null && !$store->hasCurrentSchema()) {
                $result->setStatus(JobResult::STATUS_CRASHED);
                $result->setMessage(
                    'The Qdrant collection is not in the hybrid schema. Recreate it in the AiConnect '
                    . 'plugin configuration ("Recreate vector collection"), then run this job again.',
                );

                return $result;
            }

            $service = new DataHarvesterService(ContentProviderResolver::default(), $ai);
            $stats = $service->run($max_indexed_per_run, $ref_ids, sweep: false);

            // What comes off the queue.
            //
            // A completed run has dealt with everything it was handed, including the references it
            // never saw: a queued object that has since been thrown away, or whose type was
            // unticked, is not yielded by the harvester and never will be, so leaving it on the
            // queue would mean a row that is retried every five minutes for ever.
            //
            // A run that stopped early is the opposite case - the references it did not reach are
            // still due - so only the ones it visited are taken off.
            $done = $stats['stopped'] ? $stats['visited_ref_ids'] : $ref_ids;
            $queue->forget($done);

            $result_message = sprintf(
                'queued=%d objects<br> processed=%d objects<br> indexed=%d documents<br>'
                . ' skipped=%d objects<br> failed=%d objects<br> dequeued=%d objects<br>'
                . ' still queued=%d objects',
                \count($ref_ids),
                $stats['processed'],
                $stats['indexed'],
                $stats['skipped'],
                $stats['failed'],
                \count($done),
                $queue->size(),
            );

            if (($stats['stop_reason'] ?? null) === 'memory_guard') {
                $result_message .= sprintf(
                    '<br> stopped early: memory usage reached the %d%% safety threshold, will resume next run.',
                    Config::MEMORY_GUARD_THRESHOLD_PERCENT,
                );
            }

            $result->setStatus(JobResult::STATUS_OK);
        } catch (\Throwable $e) {
            $log_message = 'Index queue run failed: ' . "\n"
                . ' Message: ' . $e->getMessage() . "\n"
                . ' Line: ' . $e->getLine() . "\n"
                . ' Trace: ' . $e->getTraceAsString();
            ilAiConnectPlugin::getLogger()->error($log_message);

            $result_message = 'Index queue run failed: ' . $e->getMessage() . ' Line: ' . $e->getLine();
            $result->setStatus(JobResult::STATUS_CRASHED);
        }

        $result->setMessage($result_message);

        return $result;
    }
}
