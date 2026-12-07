<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use DateTimeImmutable;

/**
 * Where the current user stands with pictures this month - for display only.
 *
 * "Sie können diesen Monat noch 12 Bilder erzeugen" is what it is for. It decides nothing:
 * `ImageGenerator::generate()` computes the same figures again, from the same queries, at the moment
 * it is called, and refuses on those. A status read a minute earlier may already be out of date.
 */
final readonly class ImageBudgetStatus
{
    /**
     * @param int $monthly_limit pictures per user per month
     * @param int $monthly_used pictures this user generated this month
     * @param int|null $global_limit pictures for the whole installation, or null when that limit is off
     * @param int $global_used pictures the whole installation generated this month
     */
    public function __construct(
        public int $monthly_limit,
        public int $monthly_used,
        public ?int $global_limit,
        public int $global_used,
        public DateTimeImmutable $month_start,
    ) {}

    public function userRemaining(): int
    {
        return max(0, $this->monthly_limit - $this->monthly_used);
    }

    public function globalRemaining(): ?int
    {
        return $this->global_limit === null ? null : max(0, $this->global_limit - $this->global_used);
    }

    /**
     * What the next request may ask for at most: the smaller of the two remainders.
     */
    public function remaining(): int
    {
        $global = $this->globalRemaining();

        return $global === null ? $this->userRemaining() : min($this->userRemaining(), $global);
    }
}
