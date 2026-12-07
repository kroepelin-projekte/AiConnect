<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

/**
 * What one image model accepts: how many pictures per request, which sizes and which file formats.
 *
 * Catalogue data, never client code, because this is exactly what differs between two models on the
 * same endpoint - FLUX.1-schnell takes one picture in one of three sizes, FLUX.2-klein-4B up to ten
 * in any multiple of 16 - and between two providers. A consumer reads it to build a form that
 * offers only what will work; `ImageGenerator::generate()` checks it again before anything is sent,
 * because an invalid request refused by the provider is a round trip at best and a billed picture
 * at worst.
 *
 * Sizes are either a fixed list (`$sizes`) or a rule (`$min_side`, `$max_side`, `$side_step`),
 * never both: a model with a list accepts nothing else.
 */
final readonly class ImageConstraints
{
    /**
     * @param int $max_images the largest `n` one request may ask for
     * @param list<string> $sizes the accepted sizes as "WIDTHxHEIGHT", or [] when the rule applies
     * @param string $default_size what a request without a size gets
     * @param list<string> $formats the file formats a caller may choose, or [] when the model decides
     * @param string|null $format_parameter the request field that carries the format
     * @param array<string, scalar> $fixed_parameters fields every request to this model carries
     */
    public function __construct(
        public int $max_images,
        public array $sizes,
        public string $default_size,
        public int $min_side = 0,
        public int $max_side = 0,
        public int $side_step = 1,
        public array $formats = [],
        public ?string $format_parameter = null,
        public array $fixed_parameters = [],
    ) {}

    /**
     * @param array<string, mixed> $data the `constraints` entry of a catalogue model
     */
    public static function fromArray(array $data): self
    {
        return new self(
            max(1, (int) ($data['max_images'] ?? 1)),
            array_values(array_map('strval', $data['sizes'] ?? [])),
            (string) ($data['default_size'] ?? '1024x1024'),
            (int) ($data['min_side'] ?? 0),
            (int) ($data['max_side'] ?? 0),
            max(1, (int) ($data['side_step'] ?? 1)),
            array_values(array_map('strval', $data['formats'] ?? [])),
            isset($data['format_parameter']) ? (string) $data['format_parameter'] : null,
            $data['fixed_parameters'] ?? [],
        );
    }

    public function hasFixedSizes(): bool
    {
        return $this->sizes !== [];
    }

    /**
     * Why a request would be refused, or null when it is acceptable.
     *
     * A reason code, not a sentence: the caller is a consumer plugin, which translates it, or the
     * exception message, which an administrator reads in the log.
     */
    public function violation(ImageRequest $request): ?string
    {
        if ($request->count < 1 || $request->count > $this->max_images) {
            return sprintf('count must be between 1 and %d, %d given', $this->max_images, $request->count);
        }

        $size = $request->size ?? $this->default_size;

        if ($this->hasFixedSizes()) {
            if (!in_array($size, $this->sizes, true)) {
                return sprintf('size must be one of %s, "%s" given', implode(', ', $this->sizes), $size);
            }
        } else {
            $sides = self::parseSize($size);

            if ($sides === null) {
                return sprintf('size must look like 1024x1024, "%s" given', $size);
            }

            foreach ($sides as $side) {
                if ($side < $this->min_side || $side > $this->max_side || $side % $this->side_step !== 0) {
                    return sprintf(
                        'width and height must be multiples of %d between %d and %d, "%s" given',
                        $this->side_step,
                        $this->min_side,
                        $this->max_side,
                        $size,
                    );
                }
            }
        }

        if ($request->format !== null) {
            if ($this->formats === [] || $this->format_parameter === null) {
                return 'this model does not let the caller choose a format';
            }

            if (!in_array($request->format, $this->formats, true)) {
                return sprintf('format must be one of %s, "%s" given', implode(', ', $this->formats), $request->format);
            }
        }

        return null;
    }

    /**
     * The request fields for an acceptable request. Call violation() first.
     *
     * @return array<string, scalar>
     */
    public function requestParameters(ImageRequest $request): array
    {
        $parameters = $this->fixed_parameters;
        $parameters['n'] = $request->count;
        $parameters['size'] = $request->size ?? $this->default_size;

        if ($request->format !== null && $this->format_parameter !== null) {
            $parameters[$this->format_parameter] = $request->format;
        }

        return $parameters;
    }

    /**
     * @return array{0:int, 1:int}|null
     */
    private static function parseSize(string $size): ?array
    {
        if (preg_match('/^(\d{1,5})x(\d{1,5})$/', $size, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
    }
}
