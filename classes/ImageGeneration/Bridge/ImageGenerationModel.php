<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration\Bridge;

use Symfony\AI\Platform\Model;

/**
 * A model that turns a prompt into pictures through an OpenAI-shaped `/v1/images/generations`
 * endpoint.
 *
 * A class of its own for the same reason `CompletionsModel` and `EmbeddingsModel` are: the model
 * clients and result converters of a provider pick the request they answer by the model's class,
 * and the catalogue lists that class per model. Nothing else lives here.
 */
class ImageGenerationModel extends Model {}
