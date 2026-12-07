<?php

declare(strict_types=1);

use AiConnect\DataHarvester\AiIndexingContext;
use AiConnect\DataHarvester\Config;
use AiConnect\DataHarvester\ContentProviderResolver;
use AiConnect\DataHarvester\DataHarvesterService;
use ILIAS\Cron\CronJob;
use ILIAS\Cron\Job\JobResult;
use ILIAS\Cron\Job\Schedule\JobScheduleType;

class AiConnectDataHarvesterCronJob extends CronJob
{
    private const string ID = 'aiconnect_data_harvester';

    public function getTitle(): string
    {
        return 'AiConnect - DataHarvester';
    }

    public function getDescription(): string
    {
        return 'This cron job reads data from ILIAS objects, vectorises them for AI similarity search.';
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
            JobScheduleType::IN_HOURS,
            JobScheduleType::IN_DAYS,
        ];
    }

    public function getDefaultScheduleType(): JobScheduleType
    {
        return JobScheduleType::IN_HOURS;
    }

    public function getDefaultScheduleValue(): ?int
    {
        return 1;
    }

    public function run(): JobResult
    {
        global $DIC;

        set_time_limit(1200);

        $result = new JobResult();
        $result->setStatus(JobResult::STATUS_NO_ACTION);
        $settings = ilAiConnectPlugin::getSettings();

        try {
            $resolver = ContentProviderResolver::default();

            $ai = new AiIndexingContext(
                Config::COLLECTION_NAME,
                (int) $settings->get('documents_per_batch', (string) Config::DOCUMENTS_PER_BATCH_FALLBACK),
                Config::EMBEDDING_DIMENSIONS,
                (int) $settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
                (int) $settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
            );
            // Quickfix to avoid running against an unconfigured collection
            $store = $ai->getStore();

            // A collection created before the hybrid schema stores its dense vector unnamed, and
            // every point this harvester writes names it. Qdrant would refuse each of those writes
            // one by one and the run would report nothing but failures, so it is stopped here with
            // the sentence that says what to do about it instead.
            if ($store !== null && !$store->hasCurrentSchema()) {
                $result->setStatus(JobResult::STATUS_CRASHED);
                $result->setMessage(
                    'The Qdrant collection is not in the hybrid schema. Recreate it in the AiConnect '
                    . 'plugin configuration ("Recreate vector collection"), then run this job again.',
                );

                return $result;
            }
            $service = new DataHarvesterService($resolver, $ai);
            $stats = $service->run(max_indexed_per_run: (int) $settings->get('max_indexed_per_run', (string) Config::MAX_INDEXED_PER_RUN_FALLBACK));

            $result_message = sprintf(
                // processed, skipped, failed and swept count **objects**; indexed counts
                // **documents**, and since sub-documents those are no longer the same unit - one
                // edited wiki is one processed object and one indexed document, while a new wiki
                // of three hundred pages is one processed object and three hundred and one
                // indexed documents. Saying so here is cheaper than an administrator wondering
                // why the two never add up.
                'processed=%d objects<br> indexed=%d documents<br> skipped=%d objects<br>'
                . ' failed=%d objects<br> swept=%d objects',
                $stats['processed'],
                $stats['indexed'],
                $stats['skipped'],
                $stats['failed'],
                $stats['swept'],
            );

            if (($stats['stop_reason'] ?? null) === 'memory_guard') {
                $result_message .= sprintf(
                    '<br> stopped early: memory usage reached the %d%% safety threshold, will resume next run.',
                    Config::MEMORY_GUARD_THRESHOLD_PERCENT,
                );
            }

            $result->setStatus(JobResult::STATUS_OK);
        } catch (\Throwable $e) {
            $log_message = 'Harvester failed: ' . "\n"
                . ' Message: ' . $e->getMessage() . "\n"
                . ' Line: ' . $e->getLine() . "\n"
                . ' Trace: ' . $e->getTraceAsString();
            ilAiConnectPlugin::getLogger()->error($log_message);

            $result_message = 'Harvester failed: ' . $e->getMessage() . ' Line: ' . $e->getLine();
            $result->setStatus(JobResult::STATUS_CRASHED);
        }

        $result->setMessage($result_message);
        return $result;
    }

    public function hasCustomSettings(): bool
    {
        return true;
    }

    public function addCustomSettingsToForm(ilPropertyFormGUI $a_form): void
    {
        $settings = ilAiConnectPlugin::getSettings();
        $plugin = ilObjectPlugin::getPluginObjectByType(ilAiConnectPlugin::PLUGIN_ID);

        $max_indexed_per_run = new ilNumberInputGUI($plugin->txt('max_indexed_per_run_label'), 'max_indexed_per_run');
        $max_indexed_per_run->setInfo($plugin->txt('max_indexed_per_run_info'));
        $max_indexed_per_run->setRequired(true);
        $max_indexed_per_run->setMinValue(1);
        $max_indexed_per_run->setValue($settings->get('max_indexed_per_run', (string) Config::MAX_INDEXED_PER_RUN_FALLBACK));
        $a_form->addItem($max_indexed_per_run);

        $documents_per_batch = new ilNumberInputGUI($plugin->txt('documents_per_batch_label'), 'documents_per_batch');
        $documents_per_batch->setInfo($plugin->txt('documents_per_batch_info'));
        $documents_per_batch->setRequired(true);
        $documents_per_batch->setMinValue(1);
        $documents_per_batch->setValue($settings->get('documents_per_batch', (string) Config::DOCUMENTS_PER_BATCH_FALLBACK));
        $a_form->addItem($documents_per_batch);
    }

    public function saveCustomSettings(ilPropertyFormGUI $a_form): bool
    {
        $settings = ilAiConnectPlugin::getSettings();
        $settings->set('max_indexed_per_run', (string) $a_form->getInput('max_indexed_per_run'));
        $settings->set('documents_per_batch', (string) $a_form->getInput('documents_per_batch'));
        return true;
    }
}
