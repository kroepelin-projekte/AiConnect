<?php

declare(strict_types=1);

namespace AiConnect;

use AiConnect\Chat\ChatPlatform;
use AiConnect\Platform\Catalog\HeuristicModelCatalog;
use AiConnect\Platform\Catalog\ModelCatalogSnapshot;
use AiConnect\Platform\Catalog\ModelClassifier;
use AiConnect\Platform\Catalog\ModelKind;
use AiConnect\Platform\ModelId;
use AiConnect\Platform\PlatformConfig;
use ilAiConnectPlugin;
use Symfony\AI\Platform\ModelCatalog\CompositeModelCatalog;
use Symfony\AI\Platform\ModelCatalog\InMemoryModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * Which models the configured platform offers, for the selects in the administration and for the
 * catalogue Symfony AI routes requests by.
 *
 * Every answer comes from the last downloaded model list (`ModelCatalogSnapshot`) - there is no
 * list of models in this plugin any more, and no provider name. Model ids are plain ids, as the
 * platform spells them; the `"<Platform>: "` prefix of earlier versions is gone (see
 * `Platform\ModelId`).
 *
 * The runtime catalogue follows the pattern Symfony AI 1.0 configures through its bundle (#2748),
 * built from the library's own classes because ILIAS has no bundle: the known models first, in an
 * `InMemoryModelCatalog`, and a catalogue behind them that answers for any id. The second part is
 * what keeps a configured model that is missing from the list from turning into an error here.
 */
final class PlatformModelCatalog
{
    /** The setting that holds the embedding model; the chat model's is ChatPlatform::SETTING_MODEL. */
    public const string SETTING_EMBEDDINGS_MODEL = 'embeddings_model';

    /**
     * The chat models, as id => id.
     *
     * @return array<string, string>
     */
    public static function getCompletionModels(): array
    {
        return self::idsOfKind(ModelKind::Chat);
    }

    /**
     * @return array<string, string>
     */
    public static function getEmbeddingModels(): array
    {
        return self::idsOfKind(ModelKind::Embeddings);
    }

    /**
     * Everything listed that is neither of $kind nor a picture model nor excluded.
     *
     * Not offered in any select. `ChatPlatform` counts these as available, so that a chat model
     * configured before - typed in by hand, or classified differently by an earlier version - is
     * used rather than replaced. Picture models are never among them: an image model used as a chat
     * model is precisely what `tests/Manual/image_generation.php wiring` is there to catch.
     *
     * @return array<string, string>
     */
    public static function getOtherModels(ModelKind $kind): array
    {
        $models = [];
        foreach (self::currentIds() as $id) {
            $id_kind = ModelClassifier::classify($id);
            if ($id_kind === $kind || $id_kind === ModelKind::Image || ModelClassifier::isExcluded($id)) {
                continue;
            }
            $models[$id] = $id;
        }

        return $models;
    }

    /**
     * The first chat model in list order: the fallback when the configured one has disappeared
     * from the platform's list.
     */
    public static function getDefaultCompletionModel(): ?string
    {
        return array_key_first(self::getCompletionModels());
    }

    /**
     * The picture models that can be offered: those whose constraints the plugin knows (see
     * `ImageGeneration\Bridge\ImageModelCatalog`) and, once a list has been downloaded, that the
     * platform lists as well. Before the first download the known ones are offered unfiltered -
     * the switch is off by default and nothing is spent until somebody turns it on.
     *
     * Empty when the API standard has no picture endpoint: image generation is optional.
     *
     * @return array<string, string>
     */
    public static function getImageModels(): array
    {
        $catalog = PlatformFactory::imageCatalog();
        if ($catalog === null) {
            return [];
        }

        $listed = self::currentIds();
        $models = [];
        foreach (array_keys($catalog->getModels()) as $id) {
            if ($listed === [] || in_array($id, $listed, true)) {
                $models[$id] = $id;
            }
        }

        return $models;
    }

    /**
     * First image model in catalogue order, the preselection and the fallback when the configured
     * one has disappeared - the counterpart of getDefaultCompletionModel().
     */
    public static function getDefaultImageModel(): ?string
    {
        return array_key_first(self::getImageModels());
    }

    /**
     * The catalogue Symfony AI resolves chat and embedding model names against.
     *
     * The two configured models come last and win: an administrator who set a model as the
     * embedding model has said what it is, and ModelClassifier only guesses from the id. Without
     * this, an embedding model whose name the classifier does not know (`voyage-3`) would resolve
     * to a completions model, and every embedding request would fail in the completions client
     * before it is sent - the harvester and the search with it. Picture models are left to the
     * heuristic, which refuses them: configured as a chat or embedding model, they are a mistake,
     * not a statement.
     */
    public static function symfonyCatalog(): ModelCatalogInterface
    {
        $known = [];
        foreach (self::currentIds() as $id) {
            $kind = ModelClassifier::classify($id);
            if ($kind === ModelKind::Chat || $kind === ModelKind::Embeddings) {
                $known[$id] = HeuristicModelCatalog::entryFor($kind);
            }
        }

        $settings = ilAiConnectPlugin::getSettings();
        $configured = [
            ModelKind::Chat->value => ModelId::normalize($settings->get(ChatPlatform::SETTING_MODEL, '')),
            ModelKind::Embeddings->value => ModelId::normalize($settings->get(self::SETTING_EMBEDDINGS_MODEL, '')),
        ];
        foreach ($configured as $kind => $id) {
            if ($id !== '' && ModelClassifier::classify($id) !== ModelKind::Image) {
                $known[$id] = HeuristicModelCatalog::entryFor(ModelKind::from($kind));
            }
        }

        return new CompositeModelCatalog([
            new InMemoryModelCatalog($known),
            new HeuristicModelCatalog(),
        ]);
    }

    /**
     * The downloaded model ids - or none, when they were downloaded from a platform the `.env` file
     * no longer names.
     *
     * Every answer of this class goes through here. A list of another platform is worse than no
     * list: it would offer that platform's models in the selects, and `ChatPlatform` would take a
     * model from it for one the new platform still has to be asked about. With no list, the
     * configured models are used as they are and the form falls back to text fields until somebody
     * downloads the new platform's list.
     *
     * @return list<string>
     */
    public static function currentIds(): array
    {
        $snapshot = self::snapshot();

        return $snapshot->isFrom(PlatformConfig::forChat()) ? $snapshot->ids() : [];
    }

    /**
     * Whether a list was downloaded, but from another platform than the configured one.
     */
    public static function isStale(): bool
    {
        $snapshot = self::snapshot();

        return $snapshot->fetchedAt() !== null && !$snapshot->isFrom(PlatformConfig::forChat());
    }

    /**
     * The stored list as it is, whichever platform it came from - for the administration's status
     * display. Everything that offers or resolves a model uses currentIds() instead.
     */
    public static function snapshot(): ModelCatalogSnapshot
    {
        return new ModelCatalogSnapshot(ilAiConnectPlugin::getSettings());
    }

    /**
     * @return array<string, string>
     */
    private static function idsOfKind(ModelKind $kind): array
    {
        $models = [];
        foreach (self::currentIds() as $id) {
            if (ModelClassifier::classify($id) === $kind && !ModelClassifier::isExcluded($id)) {
                $models[$id] = $id;
            }
        }

        return $models;
    }
}
