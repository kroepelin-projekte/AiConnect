<?php

declare(strict_types=1);

namespace AiConnect\Store;

use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One HTTP conversation with the Qdrant REST API.
 *
 * Small on purpose. The Symfony AI Qdrant bridge knows only a single unnamed vector per point - no
 * named vectors, no sparse vectors, no `prefetch`, no fusion - which is exactly what this plugin's
 * hybrid collection is made of, so the bridge has to be bypassed for both reading and writing.
 * Bypassing it means owning the transport, and owning the transport once is better than the three
 * hand-rolled copies that had started to accumulate.
 *
 * Deliberately not rate limited: the store is reached over the local network, unlike the paid
 * embedding API that the rate limiter guards.
 */
final class QdrantClient
{
    private ?HttpClientInterface $http_client = null;

    public function __construct(
        private readonly string $host,
        private readonly string $api_key,
        private readonly float $timeout_seconds,
        ?HttpClientInterface $http_client = null,
    ) {
        $this->http_client = $http_client;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the decoded response body
     *
     * @throws QdrantException on a missing host, a transport failure or a non-2xx answer
     */
    public function request(string $method, string $path, array $payload = []): array
    {
        $host = rtrim($this->host, '/');
        if ($host === '') {
            throw new QdrantException('The Qdrant host is not configured.');
        }

        $headers = ['Content-Type' => 'application/json'];
        if ($this->api_key !== '') {
            $headers['api-key'] = $this->api_key;
        }

        $options = ['headers' => $headers, 'timeout' => $this->timeout_seconds];
        if ($payload !== []) {
            $options['json'] = $payload;
        }

        try {
            $response = $this->httpClient()->request($method, $host . '/' . ltrim($path, '/'), $options);
            $status = $response->getStatusCode();
            // false, so that an error body is read rather than turned into an exception whose text
            // says only "500" - Qdrant explains refusals in the body and those explanations are the
            // difference between a five minute and a five hour schema problem.
            $content = $response->getContent(false);
        } catch (\Throwable $e) {
            throw new QdrantException(
                sprintf('Qdrant request "%s %s" failed: %s', $method, $path, $e->getMessage()),
                0,
                $e,
            );
        }

        if ($status < 200 || $status >= 300) {
            throw new QdrantException(sprintf(
                'Qdrant request "%s %s" failed with status %d: %s',
                $method,
                $path,
                $status,
                $content,
            ));
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function httpClient(): HttpClientInterface
    {
        return $this->http_client ??= new CurlHttpClient();
    }
}
