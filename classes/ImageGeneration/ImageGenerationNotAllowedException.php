<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use Exception;

/**
 * The current user may not generate pictures at all - as opposed to `ImageLimitExceededException`,
 * where they may, but not this month.
 *
 * `$reason` says why, so that a consumer that shows the button anyway can say something more useful
 * than "no". A consumer that asks `ImageGeneratorInterface::isAllowed()` first never sees this.
 */
class ImageGenerationNotAllowedException extends Exception
{
    /** The administration has not switched image generation on. */
    public const string REASON_INACTIVE = 'inactive';

    /** No platform offers an image model, or the configured one cannot be reached. */
    public const string REASON_UNAVAILABLE = 'unavailable';

    /** The shared anonymous account, which a per-user limit cannot apply to. */
    public const string REASON_ANONYMOUS = 'anonymous';

    /** None of the user's roles is on the list. */
    public const string REASON_ROLE = 'role';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('AiConnect image generation is not available to this user: ' . $reason . '.');
    }
}
