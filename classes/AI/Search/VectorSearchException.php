<?php

declare(strict_types=1);

namespace AiConnect\Search;

/**
 * Thrown when a search could not be carried out - the embedding call failed, the store was
 * unreachable, or it answered with something unusable.
 *
 * This is deliberately the only exception type the search API throws, so a consumer can degrade to
 * "search is currently unavailable" with a single catch instead of knowing about the HTTP client
 * and platform exceptions underneath. The original error is always kept as the previous exception
 * and written to the AiConnect log before this one is raised.
 */
final class VectorSearchException extends \RuntimeException {}
