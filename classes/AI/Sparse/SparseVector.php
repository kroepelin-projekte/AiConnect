<?php

declare(strict_types=1);

namespace AiConnect\Sparse;

/**
 * A sparse vector in the shape Qdrant expects: two parallel lists, one of dimension indices and
 * one of the weights sitting in those dimensions. Every dimension not named here is zero.
 *
 * This is deliberately a value object with no idea where its numbers came from. What fills it is
 * TrigramSparseVectorizer; what consumes it is the store and the search. Keeping it dumb is what
 * makes both of those testable without a Qdrant.
 */
final readonly class SparseVector
{
    /**
     * @param list<int>   $indices dimension ids, u32, strictly ascending and without duplicates
     * @param list<float> $values  the weight of each of those dimensions, same order
     */
    private function __construct(
        public array $indices,
        public array $values,
    ) {}

    /**
     * @param array<int, float> $weights dimension id => weight, in any order
     */
    public static function fromWeights(array $weights): self
    {
        // Ascending order is not required by Qdrant, but it makes two vectors built from the same
        // text byte-for-byte identical, which is what lets a test compare them and a human diff
        // them.
        ksort($weights);

        return new self(
            array_map('intval', array_keys($weights)),
            array_values(array_map('floatval', $weights)),
        );
    }

    public static function empty(): self
    {
        return new self([], []);
    }

    public function isEmpty(): bool
    {
        return $this->indices === [];
    }

    public function count(): int
    {
        return count($this->indices);
    }

    /**
     * The representation Qdrant accepts both as a stored vector and as a query vector.
     *
     * @return array{indices: list<int>, values: list<float>}
     */
    public function toQdrant(): array
    {
        return [
            'indices' => $this->indices,
            'values' => $this->values,
        ];
    }
}
