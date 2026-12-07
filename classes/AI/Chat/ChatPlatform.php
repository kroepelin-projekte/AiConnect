<?php

declare(strict_types=1);

namespace AiConnect\Chat;

use AiConnect\Contract\AiConnectPlatformInterface;
use AiConnect\Platform\Catalog\ModelKind;
use AiConnect\Platform\ModelId;
use AiConnect\PlatformModelCatalog;
use AiConnect\UnknownPlatformException;
use ilAiConnectPlugin;
use ilSetting;
use Symfony\AI\Platform\PlatformInterface;

/**
 * Hands out the chat model a consumer asks for, or the configured one.
 *
 * Independent of the API standard, like ChatModel: the Symfony platform it is given already speaks
 * the right one.
 */
class ChatPlatform implements AiConnectPlatformInterface
{
    public const string SETTING_MODEL = 'completions_model';

    public function __construct(
        private readonly ilSetting $settings,
        private readonly PlatformInterface $platform,
    ) {}

    /**
     * @throws UnknownPlatformException if no model is configured and the platform lists none to
     *      fall back to
     */
    public function getModel(?string $model_name = null): ChatModel
    {
        $model_name = $model_name === null
            ? $this->resolveConfiguredModelName()
            : ModelId::normalize($model_name);

        return new ChatModel($this->platform, $model_name, $this->settings);
    }

    /**
     * The configured chat model - or, when the platform's model list says it is gone, the first one
     * that is left.
     *
     * The list is only trusted when there is one, and only when it came from the platform the `.env`
     * file names now. Before the first download - or after the URL changed - nothing is known about
     * what the platform offers, and the configured model - perhaps typed in by hand because the
     * platform has no `/v1/models` - is used as it is. If the platform does not know it either, it
     * says so in its own words.
     *
     * The fallback is persisted, so that the administration shows the model actually in use and the
     * switch happens once rather than on every request. Only the chat model falls back: a different
     * embedding model would make every vector in the index meaningless, and that is a decision for
     * an administrator, not for a request.
     *
     * @throws UnknownPlatformException
     */
    private function resolveConfiguredModelName(): string
    {
        $configured = ModelId::normalize($this->settings->get(self::SETTING_MODEL, ''));
        $listed = PlatformModelCatalog::currentIds();
        $available = PlatformModelCatalog::getCompletionModels() + PlatformModelCatalog::getOtherModels(ModelKind::Chat);

        if ($configured !== '' && ($listed === [] || isset($available[$configured]))) {
            return $configured;
        }

        $fallback = PlatformModelCatalog::getDefaultCompletionModel();
        if ($fallback === null) {
            if ($configured !== '') {
                return $configured;
            }

            throw new UnknownPlatformException('No chat model is configured, and the platform lists none to fall back to.');
        }

        ilAiConnectPlugin::getLogger()->warning(sprintf(
            'Configured chat model "%s" is not offered by the platform any more; falling back to "%s".',
            $configured !== '' ? $configured : '(none)',
            $fallback,
        ));
        $this->settings->set(self::SETTING_MODEL, $fallback);

        return $fallback;
    }
}
