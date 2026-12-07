<?php

declare(strict_types=1);

namespace AiConnect;

use Symfony\AI\Store\Document\VectorDocumentInterface;
use Symfony\AI\Store\Query\QueryInterface;
use Symfony\AI\Store\StoreInterface;

final class AccessControlledStore implements StoreInterface
{
    public function __construct(
        private StoreInterface $inner,
        /** @var list<string> */
        private array $user_roles,
        private int $top_k,
    ) {}

    public function add(VectorDocumentInterface|array $documents): void
    {
        $this->inner->add($documents);
    }

    public function count(): int
    {
        return $this->inner->count();
    }

    public function query(QueryInterface $query, array $options = []): iterable
    {
        $filter = [
            'should' => array_values(array_filter([
                $this->user_roles !== [] ? [
                    'key' => 'roles',
                    'match' => ['any' => $this->user_roles],
                ] : null,
            ])),
        ];

        // Store-/Bridge-specific options
        $options['filter'] = $filter;

        // Chunk limit (top_k)
        $options['limit'] = $this->top_k;

        return $this->inner->query($query, $options);
    }

    public function remove(array|string $ids, array $options = []): void
    {
        $this->inner->remove($ids, $options);
    }

    public function supports(string $queryClass): bool
    {
        return $this->inner->supports($queryClass);
    }

    public function clear(array $options = []): void
    {
        $this->inner->clear($options);
    }
}
