<?php

declare(strict_types=1);

namespace AiConnect\RateLimiter;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Writes the HTTP status and the beginning of the body of every error response from the AI
 * provider to the plugin log.
 *
 * Symfony AI's result converters turn an error response into an exception whose message is the
 * OpenAI-style `error.message` - and when the provider answers in another format they fall back to
 * a bare "Bad Request". That is how a platform rejecting the `dimensions` parameter showed up as nothing
 * but "Bad Request" in the log, with the provider's perfectly clear explanation thrown away. This
 * decorator keeps that explanation, for every request through the platform's HTTP client - chat,
 * embedding and image generation alike - without touching any of the code paths that use it.
 *
 * It only observes. Every chunk is passed on unchanged, a transport error included, and nothing in
 * here may throw: a logging failure must never turn into a failed model call.
 *
 * What is logged: method, URL, status and at most MAX_LOGGED_BODY bytes of the response body. The
 * request is never logged - it carries the API key in its headers and user content in its body.
 *
 * Symfony's `AsyncDecoratorTrait` would be the obvious base, and it must not be used: the ILIAS
 * setup's artifact builder loads every class in the classmap, and ILIAS's own vendor directory has
 * the HttpClient contracts but not `symfony/http-client`. A missing trait is a fatal error at class
 * declaration that no `try` catches, and it stopped `composer dump-autoload` for the whole
 * installation. Anything from that package is therefore referenced only inside method bodies, which
 * are resolved when they run - through this plugin's own autoloader.
 */
final class ProviderErrorLoggingHttpClient implements HttpClientInterface
{
    /** Enough for any provider's error message; a bound against an HTML error page from a proxy. */
    private const int MAX_LOGGED_BODY = 1000;

    public function __construct(
        private HttpClientInterface $client,
    ) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $status = 0;
        $body = '';

        $passthru = static function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, &$status, &$body): \Generator {
            try {
                if ($chunk->getError() === null) {
                    if ($chunk->isFirst()) {
                        $status = $context->getStatusCode();
                    } elseif ($status >= 400 && $chunk->isLast()) {
                        self::log($method, $url, $status, $body);
                    } elseif ($status >= 400 && \strlen($body) < self::MAX_LOGGED_BODY) {
                        $body .= $chunk->getContent();
                    }
                }
            } catch (\Throwable) {
                // Observation only; the caller gets the response exactly as it was.
            }

            yield $chunk;
        };

        return new AsyncResponse($this->client, $method, $url, $options, $passthru);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof AsyncResponse) {
            $responses = [$responses];
        }

        return new ResponseStream(AsyncResponse::stream($responses, $timeout, self::class));
    }

    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options));
    }

    private static function log(string $method, string $url, int $status, string $body): void
    {
        // Query strings are cut off: no provider endpoint used here takes a credential there, but
        // the log should not depend on that staying true.
        $url = strtok($url, '?') ?: $url;
        $body = trim(preg_replace('/\s+/', ' ', mb_strcut($body, 0, self::MAX_LOGGED_BODY)) ?? '');

        \ilAiConnectPlugin::getLogger()->error(sprintf(
            'AI provider answered %s %s with HTTP %d: %s',
            $method,
            $url,
            $status,
            $body !== '' ? $body : '(empty body)',
        ));
    }
}
