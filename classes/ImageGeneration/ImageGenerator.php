<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use AiConnect\PlatformFactory;
use AiConnect\PluginIdentity;
use AiConnect\Usage\TokenUsageHandler;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use ilSetting;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Throwable;

/**
 * The image generator behind `ilAiConnectPlugin::getImageGenerator()`.
 *
 * AiConnect pays for every picture, so AiConnect has the gate, whatever the consumer does with its
 * button: `generate()` checks permission and both limits itself, every time, and never trusts that
 * the consumer asked `isAllowed()` or `status()` first.
 *
 * Accounting follows `Model::persistTokenUsage()`: it never throws, and it counts the pictures that
 * actually came back, not the number that was asked for.
 */
final class ImageGenerator implements ImageGeneratorInterface
{
    private readonly ImageGenerationConfig $config;
    private readonly TokenUsageHandler $usage;

    public function __construct(
        private readonly ilSetting $settings,
        private readonly Container $dic,
    ) {
        $this->config = new ImageGenerationConfig($this->settings);
        $this->usage = new TokenUsageHandler();
    }

    public function isAllowed(): bool
    {
        return $this->refusal() === null;
    }

    /**
     * Why the current user may not generate, or null when they may. Public for the manual script,
     * which has to show *which* gate closed.
     */
    public function refusal(): ?string
    {
        if (!$this->config->isActive()) {
            return ImageGenerationNotAllowedException::REASON_INACTIVE;
        }

        if ($this->constraints() === null) {
            return ImageGenerationNotAllowedException::REASON_UNAVAILABLE;
        }

        $user_id = $this->dic->user()->getId();

        if ($user_id <= 0 || (defined('ANONYMOUS_USER_ID') && $user_id === ANONYMOUS_USER_ID)) {
            return ImageGenerationNotAllowedException::REASON_ANONYMOUS;
        }

        $roles = array_map('strval', $this->dic->rbac()->review()->assignedRoles($user_id));

        if (!$this->config->isAllowedFor($roles)) {
            return ImageGenerationNotAllowedException::REASON_ROLE;
        }

        return null;
    }

    public function status(): ImageBudgetStatus
    {
        $now = date_create_immutable();

        return new ImageBudgetStatus(
            $this->config->monthlyLimit(),
            $this->usage->userImagesThisMonth($now, $this->dic->user()->getId()),
            $this->config->globalLimit(),
            $this->config->globalLimit() === null ? 0 : $this->usage->globalImagesThisMonth($now),
            TokenUsageHandler::monthStart($now),
        );
    }

    public function constraints(): ?ImageConstraints
    {
        $model_name = $this->config->model();

        if ($model_name === null) {
            return null;
        }

        try {
            return PlatformFactory::imageCatalog()?->constraintsFor($model_name);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    public function model(): ?string
    {
        return $this->config->model();
    }

    public function generate(PluginIdentity $plugin_identity, string $prompt, ?ImageRequest $request = null): array
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            throw new ImageGenerationNotAllowedException($refusal);
        }

        $request ??= new ImageRequest();
        $constraints = $this->constraints();
        $model_name = (string) $this->config->model();

        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new InvalidImageRequestException('The prompt is empty.');
        }

        $violation = $constraints->violation($request);
        if ($violation !== null) {
            throw new InvalidImageRequestException('Image request not accepted by ' . $model_name . ': ' . $violation . '.');
        }

        // The request reserves what it asks for, as the token check reserves max_tokens: the
        // provider bills every picture it generates, so a request that would end past the limit is
        // refused whole rather than answered in part.
        $status = $this->status();

        if ($request->count > $status->userRemaining()) {
            throw new ImageLimitExceededException(ImageLimitExceededException::SCOPE_USER, $status->userRemaining());
        }

        $global_remaining = $status->globalRemaining();
        if ($global_remaining !== null && $request->count > $global_remaining) {
            throw new ImageLimitExceededException(ImageLimitExceededException::SCOPE_GLOBAL, $global_remaining);
        }

        $platform = (new PlatformFactory($this->settings))->getImagePlatform();
        if ($platform === null) {
            throw new ImageGenerationNotAllowedException(ImageGenerationNotAllowedException::REASON_UNAVAILABLE);
        }

        $model_id = $model_name;

        $result = $platform->invoke($model_name, $prompt, $constraints->requestParameters($request))->getResult();

        $parts = $result instanceof MultiPartResult ? $result->getContent() : [$result];
        $binaries = array_values(array_filter($parts, static fn($part): bool => $part instanceof BinaryResult));

        $token_usage = $result->getMetadata()->get('token_usage');
        $this->persistUsage(
            $plugin_identity,
            $model_id,
            count($binaries),
            $token_usage instanceof TokenUsageInterface ? $token_usage : null,
        );

        // The model's own name without its vendor prefix: "FLUX.1-schnell" is what a reader can look
        // up, "black-forest-labs/…" is the platform's key for it.
        $label = $this->label(basename($model_name));
        $images = [];

        foreach ($binaries as $binary) {
            $bytes = $binary->getContent();
            $marked = ImageProvenance::mark($bytes, $model_id, $label);

            $images[] = new GeneratedImage(
                $marked ?? $bytes,
                $binary->getMimeType() ?? 'application/octet-stream',
                $model_id,
                $label,
                $marked !== null,
            );
        }

        return $images;
    }

    /**
     * Never throws: accounting must not turn a picture that was generated - and billed - into an
     * error the consumer sees, and must not hide the picture from them.
     */
    private function persistUsage(
        PluginIdentity $plugin_identity,
        string $model_id,
        int $image_count,
        ?TokenUsageInterface $token_usage,
    ): void {
        try {
            $now = date_create_immutable();
            $user_id = $this->dic->user()->getId();
            $input = $token_usage?->getPromptTokens() ?? 0;
            $output = $token_usage?->getCompletionTokens() ?? 0;
            $total = $token_usage?->getTotalTokens() ?? ($input + $output);

            $this->usage->saveTokenUsage(
                $now,
                $plugin_identity,
                $model_id,
                $user_id,
                $input,
                $output,
                $total,
                TokenUsageHandler::USAGE_TYPE_IMAGE,
                $image_count,
            );

            $this->usage->logRequestDetail(
                $now,
                $plugin_identity,
                $model_id,
                $user_id,
                $input,
                $output,
                0,
                0,
                $total,
                1,
                0,
                '',
                TokenUsageHandler::USAGE_TYPE_IMAGE,
                $image_count,
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->error('Could not record image usage: ' . $e->getMessage());
        }
    }

    /**
     * "Mit KI erzeugt (…)" in the current user's language, for the visible label and the credit in
     * the embedded marking. A missing plugin object is no reason to fail a picture that has already
     * been paid for, so the English wording stands in.
     */
    private function label(string $model): string
    {
        try {
            $plugin = $this->dic['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID);

            return sprintf($plugin->txt('image_ai_label'), $model);
        } catch (Throwable) {
            return sprintf('Generated with AI (%s)', $model);
        }
    }
}
