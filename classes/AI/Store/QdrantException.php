<?php

declare(strict_types=1);

namespace AiConnect\Store;

/**
 * Anything that went wrong while talking to Qdrant: an unreachable host, a refused request, an
 * answer that was not JSON. One type so that a caller can decide what an unreachable store means
 * for it with a single catch - the harvester logs and carries on, a search degrades.
 */
final class QdrantException extends \RuntimeException {}
