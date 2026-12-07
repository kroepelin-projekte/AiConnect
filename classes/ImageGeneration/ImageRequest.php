<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

/**
 * What a consumer asks for besides the prompt. Every field has a default the configured model
 * accepts, so `new ImageRequest()` is always a valid request: one picture, in the model's default
 * size and its default format.
 */
final readonly class ImageRequest
{
    /**
     * @param int $count how many pictures (`n`)
     * @param string|null $size "WIDTHxHEIGHT", or null for the model's default
     * @param string|null $format one of `ImageConstraints::$formats`, or null to let the model decide
     */
    public function __construct(
        public int $count = 1,
        public ?string $size = null,
        public ?string $format = null,
    ) {}
}
