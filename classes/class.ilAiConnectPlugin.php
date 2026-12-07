<?php

declare(strict_types=1);

use AiConnect\DataHarvester\RepositoryEventHandler;
use AiConnect\ImageGeneration\ImageGenerator;
use AiConnect\ImageGeneration\ImageGeneratorInterface;
use AiConnect\Platform\PlatformConfig;
use AiConnect\PlatformFactory;
use AiConnect\Search\QdrantVectorSearch;
use AiConnect\Search\VectorSearchInterface;
use AiConnect\UnknownPlatformException;
use AiConnect\Contract\AiConnectPlatformInterface;
use ILIAS\Cron\CronJob;
use ILIAS\Cron\Job\JobProvider;

require_once __DIR__ . '/../vendor/autoload.php';

class ilAiConnectPlugin extends ilUserInterfaceHookPlugin implements JobProvider
{
    public const string PLUGIN_ID = 'kpg_aiconnect';

    public function isActive(): bool
    {
        if (!file_exists(__DIR__ . '/../vendor/autoload.php')) {
            return false;
        }

        // The platform's URL, API standard and key live in the plugin's .env file, not in the
        // settings - see AiConnect\Config\Secrets for why. Without all three nothing this plugin
        // offers can work, so the plugin reports itself inactive rather than failing later inside a
        // model call. There is no built-in URL to fall back to.
        if (!PlatformConfig::forChat()->isComplete()) {
            return false;
        }

        return parent::isActive();
    }

    public static function getSettings(): ilSetting
    {
        return new ilSetting(self::class);
    }

    public static function getLogger(): ilLogger
    {
        return ilLoggerFactory::getLogger(self::class);
    }

    /**
     * The chat platform configured in the plugin's .env file.
     *
     * @param string|null $platform_name ignored; kept so that a consumer written against the version
     *                                   that chose a platform by name still runs
     * @throws UnknownPlatformException when the .env file does not describe a usable platform
     */
    public function getPlatform(?string $platform_name = null): AiConnectPlatformInterface
    {
        return (new PlatformFactory(self::getSettings()))->getChatPlatform();
    }

    /**
     * Read access to the vector store for other plugins.
     *
     * An instance method rather than a static one, deliberately: unlike getSettings() and
     * getLogger(), which hand out stateless handles, a vector search only makes sense when this
     * plugin is active and configured. A consumer therefore has to hold the plugin object to call
     * isActive() on it anyway, and this mirrors getPlatform().
     *
     * The returned object is safe to hand a query from any user: it searches as the user of the
     * current request and returns only objects that user may read.
     */
    public function getVectorSearch(): VectorSearchInterface
    {
        global $DIC;

        return new QdrantVectorSearch(self::getSettings(), $DIC);
    }

    /**
     * Text-to-image for other plugins.
     *
     * Always an object, never null, and never an exception: a platform without image models, a
     * switched-off feature and a user without the role all answer `isAllowed() === false`, which is
     * the one question a consumer has to ask before it shows its button. `generate()` asks it again
     * itself - AiConnect pays for every picture and does not rely on the consumer having checked.
     */
    public function getImageGenerator(): ImageGeneratorInterface
    {
        global $DIC;

        return new ImageGenerator(self::getSettings(), $DIC);
    }

    public function getCronJobInstances(): array
    {
        return [
            new AiConnectDataHarvesterCronJob(),
            new AiConnectIndexQueueCronJob(),
        ];
    }

    /**
     * @throws ilException
     */
    public function getCronJobInstance(string $jobId): CronJob
    {
        if ($jobId === 'aiconnect_data_harvester') {
            return new AiConnectDataHarvesterCronJob();
        }

        if ($jobId === 'aiconnect_index_queue') {
            return new AiConnectIndexQueueCronJob();
        }

        self::getLogger()->error("Unknown cron job ID: $jobId");
        throw new ilException("Unknown cron job ID: $jobId");
    }

    /**
     * The ILIAS events this plugin listens to, declared in `plugin.xml`.
     *
     * Called by `ilAppEventHandler::raise()` inside the request that changed something, so the
     * contract is narrow: be quick, and never throw. An object being created must not fail because
     * a vector store is slow, and a listener that throws would do exactly that - which is why the
     * handler catches everything itself and why this method adds a second net around it.
     *
     * What it actually does is deliberately small: a deleted object is taken out of the index, and
     * a changed one is written on a queue that `AiConnectIndexQueueCronJob` works off. Nothing is
     * embedded here. See `AiConnect\DataHarvester\RepositoryEventHandler`.
     *
     * @param array<string, mixed> $a_parameter
     */
    public function handleEvent(string $a_component, string $a_event, array $a_parameter): void
    {
        try {
            RepositoryEventHandler::instance()->handle($a_component, $a_event, $a_parameter);
        } catch (\Throwable $e) {
            self::getLogger()->error('AiConnect could not handle event ' . $a_component . '/'
                . $a_event . ': ' . $e->getMessage());
        }
    }
}
