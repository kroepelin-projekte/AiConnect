<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration\Bridge;

use AiConnect\ImageGeneration\ImageConstraints;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * A platform's image models, and what each of them accepts.
 *
 * What an API standard with a picture endpoint provides; `PlatformFactory::imageCatalog()` picks
 * the one for the configured standard.
 */
interface ImageModelCatalogInterface extends ModelCatalogInterface
{
    /**
     * @throws ModelNotFoundException
     */
    public function constraintsFor(string $model_name): ImageConstraints;
}
