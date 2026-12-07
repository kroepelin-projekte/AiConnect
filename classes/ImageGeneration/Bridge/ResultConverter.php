<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration\Bridge;

use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\BinaryResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Turns an OpenAI-shaped image response into one `BinaryResult` per picture, wrapped in a
 * `MultiPartResult` - always, even for a single image, so the caller has one shape to read.
 *
 * Both answers the OpenAI shape allows are accepted: `b64_json`, which some platforms always send,
 * and `url`, which others send by default. A URL is fetched once, through the same HTTP client,
 * because the pictures behind such URLs expire within the hour and a consumer that stores the URL
 * instead of the picture would have a broken image by the afternoon.
 *
 * The MIME type is read from the bytes rather than trusted from the request: a model that ignores
 * `output_format` must not produce a PNG labeled as JPEG.
 */
class ResultConverter implements ResultConverterInterface
{
    public function __construct(private readonly HttpClientInterface $http_client) {}

    public function supports(Model $model): bool
    {
        return $model instanceof ImageGenerationModel;
    }

    public function convert(RawResultInterface $result, array $options = []): MultiPartResult
    {
        $response = $result->getObject();
        $status = $response->getStatusCode();

        if ($status === 401 || $status === 403) {
            throw new AuthenticationException($this->errorMessage($response->getContent(false)) ?? 'Unauthorized');
        }

        if ($status === 429) {
            $retry_after = $response->getHeaders(false)['retry-after'][0] ?? null;
            throw new RateLimitExceededException(
                $retry_after !== null ? (int) $retry_after : null,
                $this->errorMessage($response->getContent(false)),
            );
        }

        if ($status >= 400) {
            throw new BadRequestException($this->errorMessage($response->getContent(false)) ?? 'Bad Request (' . $status . ')');
        }

        $data = $result->getData();
        $images = [];

        foreach ($data['data'] ?? [] as $item) {
            if (isset($item['b64_json']) && is_string($item['b64_json'])) {
                $bytes = base64_decode($item['b64_json'], true);
            } elseif (isset($item['url']) && is_string($item['url'])) {
                $bytes = $this->http_client->request('GET', $item['url'])->getContent();
            } else {
                continue;
            }

            if ($bytes === false || $bytes === '') {
                continue;
            }

            $images[] = new BinaryResult($bytes, self::sniffMimeType($bytes));
        }

        if ($images === []) {
            throw new RuntimeException('The image response contains no image.');
        }

        return new MultiPartResult($images);
    }

    public function getTokenUsageExtractor(): TokenUsageExtractorInterface
    {
        return new class implements TokenUsageExtractorInterface {
            /**
             * Some platforms send no `usage` at all. OpenAI's image models do, with `input_tokens` and
             * `output_tokens` rather than the chat API's `prompt_tokens` and `completion_tokens`,
             * so both spellings are read.
             */
            public function extract(RawResultInterface $rawResult, array $options = []): ?TokenUsageInterface
            {
                $usage = $rawResult->getData()['usage'] ?? null;

                if (!is_array($usage)) {
                    return null;
                }

                $input = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
                $output = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? null;

                return new TokenUsage(
                    promptTokens: $input !== null ? (int) $input : null,
                    completionTokens: $output !== null ? (int) $output : null,
                    totalTokens: isset($usage['total_tokens']) ? (int) $usage['total_tokens'] : null,
                );
            }
        };
    }

    /**
     * The three formats an image model returns, told apart by their first bytes.
     */
    public static function sniffMimeType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    private function errorMessage(string $body): ?string
    {
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            return null;
        }

        $message = $decoded['error']['message'] ?? $decoded['message'] ?? $decoded['detail'] ?? null;

        return is_string($message) ? $message : null;
    }
}
