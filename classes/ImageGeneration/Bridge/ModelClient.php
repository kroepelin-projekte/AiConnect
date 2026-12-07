<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration\Bridge;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts a prompt to an OpenAI-compatible image generation endpoint.
 *
 * Deliberately provider-neutral: the base URL, the path and the key come in through the
 * constructor, exactly as for `Generic\Embeddings\ModelClient`, and everything that differs
 * between two providers - which fields a model accepts, `response_format` or `output_format`, how
 * many images, which sizes - is catalogue data that arrives here as `$options`. A second platform is
 * therefore a second catalogue, never a second client.
 */
class ModelClient implements ModelClientInterface
{
    private const int TIMEOUT_SECONDS = 180;

    private readonly string $base_url;

    public function __construct(
        private readonly HttpClientInterface $http_client,
        string $base_url,
        #[\SensitiveParameter]
        private readonly string $api_key,
        private readonly string $path = '/v1/images/generations',
    ) {
        $this->base_url = rtrim($base_url, '/');
    }

    public function supports(Model $model): bool
    {
        return $model instanceof ImageGenerationModel;
    }

    /**
     * @param array<string, mixed>|string $payload the prompt
     * @param array<string, mixed> $options the request fields the catalogue and the caller agreed on
     * @throws TransportExceptionInterface
     */
    public function request(Model $model, array|string $payload, array $options = []): RawHttpResult
    {
        return new RawHttpResult($this->http_client->request('POST', $this->base_url . $this->path, [
            'auth_bearer' => $this->api_key,
            'headers' => ['Content-Type' => 'application/json'],
            // A picture takes seconds, not milliseconds, and several of them longer; PHP's
            // default_socket_timeout is 60 and would cut off a batch of ten that is still coming.
            'timeout' => self::TIMEOUT_SECONDS,
            'json' => array_merge($options, [
                'model' => $model->getName(),
                'prompt' => is_string($payload) ? $payload : (string) ($payload['prompt'] ?? ''),
            ]),
        ]));
    }
}
