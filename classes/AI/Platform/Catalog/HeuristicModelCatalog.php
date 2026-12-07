<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * The last catalogue in the chain: it answers for any model id that is not a picture model.
 *
 * That is its whole purpose. A model that is configured but missing from the last catalogue
 * download - because the platform does not list it, because nobody has downloaded the catalogue
 * yet, or because the id was typed in by hand - still resolves to a model object, and the request
 * goes to the platform rather than failing inside this plugin. If the platform does not know the
 * model either, it says so, and that answer is the one worth seeing.
 *
 * Symfony's generic bridge only accepts `CompletionsModel` and `EmbeddingsModel`, so every id
 * becomes one of the two: embeddings when ModelClassifier says so, completions otherwise.
 *
 * The one refusal is a picture model. The chat and embedding platform must never route one to the
 * completions endpoint - picture models have a platform of their own (see
 * `PlatformFactory::getImagePlatform()`), and `tests/Manual/image_generation.php wiring` checks that
 * neither side knows the other's models.
 */
final class HeuristicModelCatalog extends AbstractModelCatalog
{
    public const array CHAT_CAPABILITIES = [
        Capability::INPUT_MESSAGES,
        Capability::OUTPUT_TEXT,
        Capability::OUTPUT_STREAMING,
        Capability::TOOL_CALLING,
    ];

    public const array EMBEDDING_CAPABILITIES = [
        Capability::INPUT_TEXT,
        Capability::EMBEDDINGS,
        Capability::INPUT_MULTIPLE,
    ];

    public function __construct()
    {
        $this->models = [];
    }

    public function getModel(string $modelName): Model
    {
        if ($modelName === '') {
            throw new InvalidArgumentException('Model name cannot be empty.');
        }

        $parsed = $this->parseModelName($modelName);

        return match (ModelClassifier::classify($parsed['name'])) {
            ModelKind::Image => throw new ModelNotFoundException(sprintf(
                'Model "%s" is a picture model and is not offered for chat or embeddings.',
                $parsed['name'],
            )),
            ModelKind::Embeddings => new EmbeddingsModel($parsed['name'], self::EMBEDDING_CAPABILITIES, $parsed['options']),
            default => new CompletionsModel($parsed['name'], self::CHAT_CAPABILITIES, $parsed['options']),
        };
    }

    /**
     * The catalogue entry Symfony expects for a model of this kind.
     *
     * @return array{class: class-string, capabilities: list<Capability>}
     */
    public static function entryFor(ModelKind $kind): array
    {
        return $kind === ModelKind::Embeddings
            ? ['class' => EmbeddingsModel::class, 'capabilities' => self::EMBEDDING_CAPABILITIES]
            : ['class' => CompletionsModel::class, 'capabilities' => self::CHAT_CAPABILITIES];
    }
}
