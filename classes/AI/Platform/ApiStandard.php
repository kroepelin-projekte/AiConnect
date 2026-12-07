<?php

declare(strict_types=1);

namespace AiConnect\Platform;

/**
 * The API standard the configured platform speaks - not who runs it.
 *
 * Read from `AICONNECT_PLATFORM_API` in the plugin's .env file, next to the URL it belongs to: an
 * endpoint and the protocol spoken to it only make sense together, so whoever may change the one
 * must not be able to change the other on its own. That is why there is no select for it in the
 * administration.
 *
 * Adding a standard is a case here and an arm in each `match` of `AiConnect\PlatformFactory`. The
 * chat model, the budget gates and the token accounting do not change: they talk to Symfony AI's
 * `PlatformInterface`, and the difference between two standards is what Symfony's bridges absorb.
 * Two things a new standard may not offer, and that the code already copes with: image generation
 * (no image catalogue means the feature is unavailable) and embeddings (which would then need an
 * endpoint of their own - see `PlatformConfig::forEmbeddings()`).
 */
enum ApiStandard: string
{
    /** Anything that answers `/v1/chat/completions` and `/v1/embeddings` the way OpenAI does. */
    case OpenAiCompatible = 'openai_compatible';

    /** What an absent or empty `AICONNECT_PLATFORM_API` means, so that a .env file written before the variable existed keeps working. */
    public const self DEFAULT = self::OpenAiCompatible;

    /**
     * The standard a configured value names, or null when it names none.
     *
     * Forgiving about surrounding blanks and case, and about nothing else: an alias such as
     * `openai` would silently start to mean something different the day a standard of that name
     * exists next to the compatible one.
     */
    public static function fromConfig(string $value): ?self
    {
        $value = strtolower(trim($value));

        return $value === '' ? self::DEFAULT : self::tryFrom($value);
    }

    /**
     * Every value `AICONNECT_PLATFORM_API` accepts, for the message that names them.
     *
     * Derived from the cases, so that the administration lists a new standard the moment it exists.
     *
     * @return list<string>
     */
    public static function allowedValues(): array
    {
        return array_map(static fn(self $standard): string => $standard->value, self::cases());
    }
}
