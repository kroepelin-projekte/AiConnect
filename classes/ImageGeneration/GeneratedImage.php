<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

/**
 * One generated picture, as bytes. AiConnect stores nothing: whether it becomes an IRSS resource, a
 * file object or nothing at all is the consumer's decision.
 *
 * The bytes already carry the machine-readable "made by AI" marking (see `ImageProvenance`), and
 * `$label` is the human-readable one - a consumer that shows the picture is expected to show the
 * label next to it. A consumer that re-encodes or scales the picture loses the embedded marking and
 * has to write it again, with `ImageProvenance::mark()`.
 */
final readonly class GeneratedImage
{
    /**
     * @param string $bytes the file content
     * @param string $mime_type image/png, image/jpeg or image/webp
     * @param string $model the id of the model that made it, as the platform names it
     * @param string $label "Generated with AI (…)" in the current user's language
     * @param bool $marked whether the provenance metadata could be written into $bytes
     */
    public function __construct(
        public string $bytes,
        public string $mime_type,
        public string $model,
        public string $label,
        public bool $marked,
    ) {}

    public function extension(): string
    {
        return match ($this->mime_type) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    public function toDataUri(): string
    {
        return 'data:' . $this->mime_type . ';base64,' . base64_encode($this->bytes);
    }
}
