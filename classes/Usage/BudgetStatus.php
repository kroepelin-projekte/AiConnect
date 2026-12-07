<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use DateTimeImmutable;

/**
 * What one user has spent in the current month and the current week, next to the limits that apply
 * to them. A snapshot, read once per request - it is what the profile page draws its bars from.
 *
 * The weekly figures are nullable as a pair: `$weekly_limit` is null exactly when no weekly limit
 * is configured, and then `weeklyPercentUsed()` and `weeklyRemaining()` are null too, so a caller
 * cannot accidentally render a 0%-of-nothing bar.
 */
final readonly class BudgetStatus
{
    public function __construct(
        public int $monthly_limit,
        public int $monthly_used,
        public ?int $weekly_limit,
        public int $weekly_used,
        public DateTimeImmutable $month_start,
        public DateTimeImmutable $week_start,
    ) {}

    public function monthlyRemaining(): int
    {
        return max(0, $this->monthly_limit - $this->monthly_used);
    }

    public function weeklyRemaining(): ?int
    {
        if ($this->weekly_limit === null) {
            return null;
        }

        return max(0, $this->weekly_limit - $this->weekly_used);
    }

    /**
     * Capped at 100: a single request may overshoot its limit, because the pre-check reserves an
     * estimate and the model's real usage is recorded afterwards. A bar past its own maximum would
     * be read as a bug rather than as a rounding difference.
     */
    public function monthlyPercentUsed(): int
    {
        return $this->percentage($this->monthly_used, $this->monthly_limit);
    }

    public function weeklyPercentUsed(): ?int
    {
        if ($this->weekly_limit === null) {
            return null;
        }

        return $this->percentage($this->weekly_used, $this->weekly_limit);
    }

    /**
     * True when the next request will be refused by one of the two limits - the same answer the
     * model adapter gives, minus the estimate for the request that has not been typed yet.
     */
    public function isExhausted(): bool
    {
        if ($this->monthlyRemaining() <= 0) {
            return true;
        }

        return $this->weeklyRemaining() !== null && $this->weeklyRemaining() <= 0;
    }

    private function percentage(int $used, int $limit): int
    {
        if ($limit <= 0) {
            return 100;
        }

        return (int) min(100, round($used * 100 / $limit));
    }
}
