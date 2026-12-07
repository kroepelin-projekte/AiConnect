<?php

declare(strict_types=1);

namespace AiConnect\RateLimiter;

use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class HttpClient
{
    private ?HttpClientInterface $httpClient = null;

    public function getHttpClient(): HttpClientInterface
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        global $DIC;

        $rate_limiter_cache_adapter = new RateLimiterCacheAdapter($DIC['global_cache']);

        $factory = new RateLimiterFactory(
            [
                'id' => 'platform_api',
                'policy' => 'token_bucket',
                'limit' => 10,
                'rate' => [
                    'interval' => '1 second',
                    'amount' => 4,
                ],
            ],
            $rate_limiter_cache_adapter,
        );

        $limiter = $factory->create('global');

        // Innermost, so that what is logged is the provider's own answer and nothing the rate
        // limiter does in front of it.
        $base_http_client = new ProviderErrorLoggingHttpClient(
            \Symfony\Component\HttpClient\HttpClient::create(),
        );
        $cache_fixed_window_rate_limiter = new CacheFixedWindowRateLimiter($limiter);

        $this->httpClient = new RateLimitedHttpClient($base_http_client, $cache_fixed_window_rate_limiter);

        return $this->httpClient;
    }
}
