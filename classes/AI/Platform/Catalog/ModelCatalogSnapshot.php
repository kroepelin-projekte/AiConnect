<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

use AiConnect\Platform\PlatformConfig;
use ilSetting;

/**
 * The platform's model list as it was when somebody last pressed *Modellkatalog abrufen*.
 *
 * A snapshot rather than a live lookup, for the reason the MCP tool catalogue is one: a request
 * that builds a chat model must not open a connection first, and an unreachable platform must not
 * add its timeout to every page that shows a select. Symfony AI 1.0's `CachedModelCatalog` would
 * fetch lazily when its TTL runs out - that is, inside whichever chat request happens to come
 * next - which is exactly what this avoids.
 *
 * Stored in `ilSetting` because it is a cache of something the platform says, not a credential.
 *
 * The list remembers **which platform it came from** - URL and API standard. When the `.env` file
 * names another platform, the list is stale: `isFrom()` says no, and `PlatformModelCatalog` then
 * treats it as absent rather than offering, or routing by, the models of a platform that is no
 * longer configured. It is never fetched again on its own; the administration says so instead.
 *
 * A failed download keeps the previous list and records the error next to it. An empty answer is a
 * failure too: a platform that suddenly lists nothing has not stopped offering every model, and
 * taking it at its word would make every configured model look gone.
 */
final class ModelCatalogSnapshot
{
    public const string SETTING = 'model_catalog_snapshot';

    /** Below the 4000 characters of a text-typed `settings.value`, with room for the error text. */
    private const int MAX_STORED_LENGTH = 3800;

    /** @var array{ids: list<string>, fetched_at: int, error: string, error_at: int, base_url: string, standard: string}|null */
    private ?array $data = null;

    public function __construct(private readonly ilSetting $settings) {}

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->data()['ids'];
    }

    public function isEmpty(): bool
    {
        return $this->ids() === [];
    }

    public function contains(string $model_id): bool
    {
        return in_array($model_id, $this->ids(), true);
    }

    /** Unix time of the last successful download, or null when there has never been one. */
    public function fetchedAt(): ?int
    {
        $at = $this->data()['fetched_at'];

        return $at > 0 ? $at : null;
    }

    /** The URL of the platform the list was downloaded from, or '' when there is no list. */
    public function sourceUrl(): string
    {
        return $this->data()['base_url'];
    }

    /** The API standard the list was downloaded with, or '' when there is no list. */
    public function sourceStandard(): string
    {
        return $this->data()['standard'];
    }

    /**
     * Whether the list was downloaded from the platform $config describes.
     *
     * False without a list, and false for a list stored before the source was recorded - such a list
     * cannot say where it came from, and downloading it once more costs a click.
     */
    public function isFrom(PlatformConfig $config): bool
    {
        return $this->fetchedAt() !== null
            && $this->sourceUrl() !== ''
            && $this->sourceUrl() === $config->base_url
            && $this->sourceStandard() === (string) $config->standard?->value;
    }

    /** The error of the last download, or '' when it succeeded. */
    public function lastError(): string
    {
        return $this->data()['error'];
    }

    /**
     * Download the list again. Never throws: the administration shows the outcome.
     *
     * @return bool whether the download succeeded
     */
    public function refresh(ModelListerInterface $lister, PlatformConfig $source): bool
    {
        $data = $this->data();

        try {
            $ids = $lister->listModelIds();
            if ($ids === []) {
                throw new ModelListingException('The platform listed no models at all.');
            }

            $data = [
                'ids' => $ids,
                'fetched_at' => time(),
                'error' => '',
                'error_at' => 0,
                'base_url' => $source->base_url,
                'standard' => (string) $source->standard?->value,
            ];
            $ok = true;
        } catch (ModelListingException $e) {
            $data['error'] = mb_substr($e->getMessage(), 0, 500);
            $data['error_at'] = time();
            $ok = false;
        }

        $this->store($data);

        return $ok;
    }

    /**
     * @return array{ids: list<string>, fetched_at: int, error: string, error_at: int, base_url: string, standard: string}
     */
    private function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $decoded = json_decode((string) $this->settings->get(self::SETTING, ''), true);
        $decoded = is_array($decoded) ? $decoded : [];

        $ids = array_values(array_filter(
            is_array($decoded['ids'] ?? null) ? $decoded['ids'] : [],
            static fn($id): bool => is_string($id) && $id !== '',
        ));

        return $this->data = [
            'ids' => $ids,
            'fetched_at' => (int) ($decoded['fetched_at'] ?? 0),
            'error' => (string) ($decoded['error'] ?? ''),
            'error_at' => (int) ($decoded['error_at'] ?? 0),
            'base_url' => (string) ($decoded['base_url'] ?? ''),
            'standard' => (string) ($decoded['standard'] ?? ''),
        ];
    }

    /**
     * @param array{ids: list<string>, fetched_at: int, error: string, error_at: int, base_url: string, standard: string} $data
     */
    private function store(array $data): void
    {
        $json = $this->encode($data);

        // `settings.value` is a 4000-character text column on some installations, and ilSetting
        // truncates rather than refuses - which would leave JSON that no longer parses and a
        // catalogue that silently reads as empty. A platform that lists hundreds of models keeps
        // the ones this plugin can use, and then as many of those as fit.
        if (strlen($json) > self::MAX_STORED_LENGTH) {
            $data['ids'] = array_values(array_filter(
                $data['ids'],
                static fn(string $id): bool => ModelClassifier::classify($id) !== ModelKind::Other
                    && !ModelClassifier::isExcluded($id),
            ));
            $json = $this->encode($data);
        }

        while (strlen($json) > self::MAX_STORED_LENGTH && $data['ids'] !== []) {
            array_pop($data['ids']);
            $json = $this->encode($data);
        }

        $this->settings->set(self::SETTING, $json);
        $this->data = $data;
    }

    /**
     * @param array{ids: list<string>, fetched_at: int, error: string, error_at: int, base_url: string, standard: string} $data
     */
    private function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
