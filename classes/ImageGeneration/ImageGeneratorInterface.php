<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use AiConnect\PluginIdentity;
use Symfony\AI\Platform\Exception\ExceptionInterface;

/**
 * Text-to-image for other plugins: `ilAiConnectPlugin::getImageGenerator()`.
 *
 * Optional in every sense. A platform without image models, a switched-off feature and a user
 * without the role all answer the same way - `isAllowed()` is false - and a consumer hides its
 * button. Nothing here is required of a consumer, and nothing breaks when it is missing.
 *
 * The user is always the one of the current request. No method takes a user id.
 */
interface ImageGeneratorInterface
{
    /**
     * Whether the current user may generate at all: switched on, a model available, not the
     * anonymous account, and one of the user's roles on the list. Says nothing about how many
     * pictures are left - that is status().
     */
    public function isAllowed(): bool;

    /**
     * For display only ("noch 12 Bilder diesen Monat"). generate() checks again, at the moment it
     * is called, and refuses on its own figures.
     */
    public function status(): ImageBudgetStatus;

    /**
     * What the configured model accepts, so a form can offer only valid sizes, counts and formats.
     * Null when no image model is available.
     */
    public function constraints(): ?ImageConstraints;

    /**
     * The configured model id as the platform names it, or null when none is available.
     */
    public function model(): ?string;

    /**
     * Generates pictures and counts them against the current user and the installation.
     *
     * Checked, in this order, before anything is sent: permission, the request against the model's
     * constraints, the user's monthly limit, the installation's monthly limit. A request for more
     * pictures than are left is refused whole - the provider bills what it generates, so there is no
     * partial answer.
     *
     * AiConnect stores nothing. The pictures come back as bytes, already carrying the
     * machine-readable AI marking, with a label for the visible one.
     *
     * @return list<GeneratedImage>
     * @throws ImageGenerationNotAllowedException the user may not generate at all
     * @throws InvalidImageRequestException the request does not fit the model; nothing was sent
     * @throws ImageLimitExceededException a monthly limit would be exceeded; nothing was sent
     * @throws ExceptionInterface the provider refused or failed
     */
    public function generate(PluginIdentity $plugin_identity, string $prompt, ?ImageRequest $request = null): array;
}
