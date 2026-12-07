<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * `GET {base}/v1/models`, the OpenAI way: `{"data": [{"id": "…"}, …]}`.
 *
 * Symfony AI has no such catalogue for its generic bridge - its API-backed catalogues (#2748) exist
 * for a few named providers only - so this is the plugin's own. It is called from the
 * administration's *Modellkatalog abrufen* button and from nowhere else: the answer is kept in
 * `ModelCatalogSnapshot`, and no chat request ever waits for this.
 */
final class OpenAiCompatibleModelLister implements ModelListerInterface
{
    private const int TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly HttpClientInterface $http_client,
        private readonly string $base_url,
        private readonly string $api_key,
    ) {}

    public function listModelIds(): array
    {
        try {
            $response = $this->http_client->request('GET', $this->base_url . '/v1/models', [
                'auth_bearer' => $this->api_key,
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);

            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new ModelListingException(sprintf('The platform answered HTTP %d to GET /v1/models.', $status));
            }

            $body = $response->toArray(false);
        } catch (ModelListingException $e) {
            throw $e;
        } catch (Throwable $e) {
            // The transport's message names the URL at most, never the headers, so it is safe to keep.
            throw new ModelListingException('GET /v1/models failed: ' . $e->getMessage(), 0, $e);
        }

        if (!isset($body['data']) || !is_array($body['data'])) {
            throw new ModelListingException('The answer to GET /v1/models has no "data" list.');
        }

        $ids = [];
        foreach ($body['data'] as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (is_string($id) && trim($id) !== '') {
                $ids[] = trim($id);
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NATURAL | SORT_FLAG_CASE);

        return $ids;
    }
}
