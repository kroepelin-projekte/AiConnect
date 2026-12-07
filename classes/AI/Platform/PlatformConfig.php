<?php

declare(strict_types=1);

namespace AiConnect\Platform;

use AiConnect\Config\Secrets;

/**
 * Where the AI platform is, which standard it speaks and the key to it - all three from the
 * plugin's .env file, none of them from `ilSetting`.
 *
 * The URL is not a secret, but it is kept with the key on purpose: whoever can change where the
 * requests go can send the key and every user's prompt somewhere else. An administrator configures
 * models and budgets; the endpoint is a decision of whoever deploys the installation.
 *
 * There is **no built-in URL**. A missing one makes the plugin report itself inactive, exactly as a
 * missing key does, and the configuration tab says which line is missing.
 *
 * Asked for by purpose - `forChat()`, `forEmbeddings()`, `forImages()` - although today all three
 * read the same lines. A standard without embeddings (Anthropic has none) would need a second
 * endpoint for the vector index, and that becomes an addition to `forEmbeddings()` rather than a
 * search for every caller that assumed there was only one.
 *
 * Nothing here throws: `ilAiConnectPlugin::isActive()` asks on every page.
 */
final readonly class PlatformConfig
{
    public const string PROBLEM_NO_URL = 'no_url';
    public const string PROBLEM_INVALID_URL = 'invalid_url';
    public const string PROBLEM_UNKNOWN_API = 'unknown_api';
    public const string PROBLEM_NO_KEY = 'no_key';

    private function __construct(
        public string $base_url,
        public string $api_key,
        public ?ApiStandard $standard,
        /** What the file says, for the message that explains why it was not understood. */
        public string $configured_standard,
    ) {}

    public static function forChat(?Secrets $secrets = null): self
    {
        return self::fromSecrets($secrets ?? Secrets::instance());
    }

    public static function forEmbeddings(?Secrets $secrets = null): self
    {
        return self::fromSecrets($secrets ?? Secrets::instance());
    }

    public static function forImages(?Secrets $secrets = null): self
    {
        return self::fromSecrets($secrets ?? Secrets::instance());
    }

    /**
     * The first thing that keeps this configuration from working, as one of the PROBLEM_*
     * constants, or null when there is none. In the order an administrator would fix them.
     */
    public function problem(): ?string
    {
        return match (true) {
            $this->base_url === '' => self::PROBLEM_NO_URL,
            !self::isHttpUrl($this->base_url) => self::PROBLEM_INVALID_URL,
            $this->standard === null => self::PROBLEM_UNKNOWN_API,
            $this->api_key === '' => self::PROBLEM_NO_KEY,
            default => null,
        };
    }

    public function isComplete(): bool
    {
        return $this->problem() === null;
    }

    /**
     * The URL without a trailing slash and without a trailing `/v1`.
     *
     * Many providers document their base URL with `/v1`, and Symfony's generic bridge appends
     * `/v1/chat/completions` itself - so both spellings of the same URL are accepted and the second
     * would otherwise produce `/v1/v1/…`.
     */
    public static function normalizeBaseUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');

        if (str_ends_with(strtolower($url), '/v1')) {
            $url = substr($url, 0, -3);
        }

        return rtrim($url, '/');
    }

    private static function fromSecrets(Secrets $secrets): self
    {
        $configured_standard = $secrets->get(Secrets::PLATFORM_API);

        return new self(
            self::normalizeBaseUrl($secrets->get(Secrets::PLATFORM_BASE_URL)),
            $secrets->get(Secrets::PLATFORM_API_KEY),
            ApiStandard::fromConfig($configured_standard),
            $configured_standard,
        );
    }

    private static function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && (string) parse_url($url, PHP_URL_HOST) !== '';
    }
}
