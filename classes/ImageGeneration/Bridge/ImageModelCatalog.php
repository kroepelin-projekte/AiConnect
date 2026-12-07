<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration\Bridge;

use AiConnect\ImageGeneration\ImageConstraints;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\ModelCatalog\AbstractModelCatalog;

/**
 * The text-to-image models AiConnect knows how to call, keyed by model id, with what each accepts.
 *
 * Curated rather than downloaded: `GET /v1/models` says that a model exists, never which sizes, how
 * many pictures or which output formats it takes - and an image request that ignores those is
 * refused by the platform after the user has waited for it. A picture model is offered only when it
 * is listed here *and*, once a model list has been downloaded, by the platform as well (see
 * `PlatformModelCatalog::getImageModels()`). The entries are about models, not about who hosts
 * them; the values were checked against a hosting platform's documentation on 2026-09-23.
 *
 * A catalogue of its own rather than part of the chat catalogue: that one feeds the completion and
 * embedding select fields and the chat platform, and an image model must never be offered as a chat
 * model or routed to the completions endpoint.
 *
 * The `constraints` entry is ignored by Symfony's catalogue and read by `constraintsFor()`: it is
 * what differs from one model to the next on the same endpoint, and it is data, so that a further
 * model needs an entry here and no new code.
 *
 * `webp` is left out of FLUX.2's formats on purpose, although platforms accept it: the provenance
 * marking (see `ImageProvenance`) is written for PNG and JPEG only, and a format AiConnect cannot
 * mark is a format it does not offer.
 */
final class ImageModelCatalog extends AbstractModelCatalog implements ImageModelCatalogInterface
{
    public function __construct()
    {
        $this->models = [
            // One picture per request, in one of three sizes. `response_format` is documented for this
            // model only; FLUX.2 answers in base64 without being asked.
            'black-forest-labs/FLUX.1-schnell' => [
                'class' => ImageGenerationModel::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::TEXT_TO_IMAGE, Capability::OUTPUT_IMAGE],
                'constraints' => [
                    'max_images' => 1,
                    'sizes' => ['1024x1024', '1792x1024', '1024x1792'],
                    'default_size' => '1024x1024',
                    'fixed_parameters' => ['response_format' => 'b64_json'],
                ],
            ],
            'black-forest-labs/FLUX.2-klein-4B' => [
                'class' => ImageGenerationModel::class,
                'capabilities' => [Capability::INPUT_TEXT, Capability::TEXT_TO_IMAGE, Capability::OUTPUT_IMAGE],
                'constraints' => [
                    'max_images' => 10,
                    'sizes' => [],
                    'default_size' => '1024x1024',
                    'min_side' => 64,
                    'max_side' => 2048,
                    'side_step' => 16,
                    'formats' => ['jpeg', 'png'],
                    'format_parameter' => 'output_format',
                ],
            ],
        ];
    }

    /**
     * @throws ModelNotFoundException
     */
    public function constraintsFor(string $model_name): ImageConstraints
    {
        if (!isset($this->models[$model_name])) {
            throw new ModelNotFoundException(sprintf('Image model "%s" not found in %s.', $model_name, self::class));
        }

        return ImageConstraints::fromArray($this->models[$model_name]['constraints'] ?? []);
    }
}
