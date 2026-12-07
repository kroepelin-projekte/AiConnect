<?php

declare(strict_types=1);

namespace AiConnect\RateLimiter;

use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class RateLimitedHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $inner,
        private CacheFixedWindowRateLimiter $limiter,
    ) {}

    /**
     * @throws TransportExceptionInterface
     * @throws ServerExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ClientExceptionInterface
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $logger = \ilAiConnectPlugin::getLogger();
        $startTime = microtime(true);
        $logger->debug('[RateLimitedHttpClient] BEFORE throttle: ' . $method . ' ' . $url);

        $this->limiter->throttle();

        $duration = microtime(true) - $startTime;
        $logger->debug('[RateLimitedHttpClient] AFTER throttle duration=' . number_format($duration, 3) . 's - ' . $method . ' ' . $url);

        return $this->inner->request($method, $url, $options);
    }

    public function stream($responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->limiter);
    }
}
