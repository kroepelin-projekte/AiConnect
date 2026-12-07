<?php

declare(strict_types=1);

namespace AiConnect;

use AiConnect\Chat\ChatPlatform;
use AiConnect\Contract\AiConnectPlatformInterface;
use AiConnect\ImageGeneration\Bridge\ImageModelCatalog;
use AiConnect\ImageGeneration\Bridge\ImageModelCatalogInterface;
use AiConnect\ImageGeneration\Bridge\ModelClient as ImageModelClient;
use AiConnect\ImageGeneration\Bridge\ResultConverter as ImageResultConverter;
use AiConnect\Platform\ApiStandard;
use AiConnect\Platform\Catalog\ModelListerInterface;
use AiConnect\Platform\Catalog\OpenAiCompatibleModelLister;
use AiConnect\Platform\PlatformConfig;
use AiConnect\RateLimiter\HttpClient;
use ilSetting;
use Symfony\AI\Platform\Bridge\Generic\Factory as GenericFactory;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;

/**
 * Builds the Symfony AI platform for the endpoint and API standard in the plugin's .env file.
 *
 * The **only** place that depends on the API standard. Every `match` below has one arm per
 * `ApiStandard` case, so a new standard is a case there and an arm here, and PHP refuses to run a
 * `match` that has none for it - nothing can quietly fall through to the wrong protocol.
 */
class PlatformFactory
{
    /**
     * The provider name Symfony AI tags results and events with. A constant rather than the
     * platform's name: which company runs the endpoint is not something this plugin knows.
     */
    private const string PROVIDER_NAME = 'aiconnect';

    public function __construct(
        private readonly ilSetting $settings,
    ) {}

    /**
     * The chat platform consumers get through `ilAiConnectPlugin::getPlatform()`.
     *
     * @throws UnknownPlatformException when the .env file does not describe a usable platform
     */
    public function getChatPlatform(): AiConnectPlatformInterface
    {
        return new ChatPlatform($this->settings, $this->build(PlatformConfig::forChat()));
    }

    /**
     * Kept so that code written against the version that chose a platform by name still runs. The
     * argument is ignored: there is one platform, and the .env file says which.
     *
     * @deprecated use getChatPlatform()
     * @throws UnknownPlatformException
     */
    public function getPlatformAdapter(?string $platform_name = null): AiConnectPlatformInterface
    {
        return $this->getChatPlatform();
    }

    /**
     * The platform the embedding model is reached through - the harvester and the vector search.
     *
     * @throws UnknownPlatformException
     */
    public function getEmbeddingPlatform(): Platform
    {
        return $this->build(PlatformConfig::forEmbeddings());
    }

    /**
     * The picture models the configured standard offers, or null when it has no picture endpoint.
     *
     * Null is an ordinary answer, not an error: image generation is optional, and a standard
     * without it simply has no *Bildmodell* to choose and no generator that says yes.
     */
    public static function imageCatalog(?PlatformConfig $config = null): ?ImageModelCatalogInterface
    {
        $standard = ($config ?? PlatformConfig::forImages())->standard;

        return match ($standard) {
            ApiStandard::OpenAiCompatible => new ImageModelCatalog(),
            null => null,
        };
    }

    /**
     * A platform that knows the picture models and nothing else, or null when there are none.
     *
     * A platform of its own rather than a second provider inside the chat one: the chat and the
     * harvester never see an image model and their path stays exactly what it was, and an image
     * request can never be routed to the completions endpoint by a catalogue that happens to know
     * the name. Same host, same key, same rate-limited HTTP client - so a picture counts against the
     * same window as everything else sent to the platform.
     */
    public function getImagePlatform(): ?Platform
    {
        $config = PlatformConfig::forImages();
        $catalog = self::imageCatalog($config);

        if ($catalog === null || !$config->isComplete()) {
            return null;
        }

        $http_client = (new HttpClient())->getHttpClient();

        return match ($config->standard) {
            ApiStandard::OpenAiCompatible => new Platform(
                [
                    new Provider(
                        self::PROVIDER_NAME . '-images',
                        [new ImageModelClient($http_client, $config->base_url, $config->api_key)],
                        [new ImageResultConverter($http_client)],
                        $catalog,
                    ),
                ],
                new CatalogBasedModelRouter(),
            ),
        };
    }

    /**
     * What asks the platform for its model list - for the administration's download button only.
     *
     * @throws UnknownPlatformException
     */
    public function createModelLister(): ModelListerInterface
    {
        $config = self::usable(PlatformConfig::forChat());

        return match ($config->standard) {
            ApiStandard::OpenAiCompatible => new OpenAiCompatibleModelLister(
                (new HttpClient())->getHttpClient(),
                $config->base_url,
                $config->api_key,
            ),
        };
    }

    /**
     * @throws UnknownPlatformException
     */
    private function build(PlatformConfig $config): Platform
    {
        $config = self::usable($config);

        return match ($config->standard) {
            // The generic bridge speaks /v1/chat/completions and /v1/embeddings, which is what
            // "OpenAI-compatible" means - less code to keep in step with symfony/ai-platform than a
            // bridge of our own.
            ApiStandard::OpenAiCompatible => GenericFactory::createPlatform(
                baseUrl: $config->base_url,
                apiKey: $config->api_key,
                httpClient: (new HttpClient())->getHttpClient(),
                modelCatalog: PlatformModelCatalog::symfonyCatalog(),
                name: self::PROVIDER_NAME,
            ),
        };
    }

    /**
     * @throws UnknownPlatformException
     */
    private static function usable(PlatformConfig $config): PlatformConfig
    {
        $problem = $config->problem();
        if ($problem !== null) {
            // The reason code names the missing line, never a value.
            throw new UnknownPlatformException(sprintf('The AI platform is not configured (%s).', $problem));
        }

        return $config;
    }
}
