<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Usage\BudgetConfig;
use AiConnect\Usage\BudgetStatus;
use AiConnect\Usage\TokenUsageHandler;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The parts of the weekly budget that can be checked without a database: how a percentage of the
 * monthly budget becomes a number of tokens, where a week begins and ends, and what the profile
 * page is told to draw.
 *
 * The queries themselves belong to manual tests - they need rows in
 * kpg_aico_token_usage and an ilSetting, which this suite deliberately has neither of.
 */
final class WeeklyBudgetTest extends TestCase
{
    public function testTheWeeklyBudgetIsAShareOfTheMonthlyOne(): void
    {
        self::assertSame(6000, BudgetConfig::weeklyTokensFor(20000, 30));
        self::assertSame(5000, BudgetConfig::weeklyTokensFor(20000, 25));
        self::assertSame(20000, BudgetConfig::weeklyTokensFor(20000, 100));
    }

    /**
     * Rounding up matters at the small end: 3% of 10 tokens is 0.3, and a weekly budget of 0 would
     * refuse every request for the whole month although the administrator only meant "not much".
     */
    public function testASmallShareStillLeavesSomethingToSpend(): void
    {
        self::assertSame(1, BudgetConfig::weeklyTokensFor(10, 3));
    }

    public function testNoMonthlyBudgetMeansNoWeeklyBudgetToDeriveFromIt(): void
    {
        self::assertNull(BudgetConfig::weeklyTokensFor(0, 30));
        self::assertNull(BudgetConfig::weeklyTokensFor(-1, 30));
    }

    public function testAPercentageOutsideTheAllowedRangeIsClamped(): void
    {
        self::assertSame(
            BudgetConfig::weeklyTokensFor(20000, BudgetConfig::MAX_WEEKLY_PERCENT),
            BudgetConfig::weeklyTokensFor(20000, 250),
        );
        self::assertSame(
            BudgetConfig::weeklyTokensFor(20000, BudgetConfig::MIN_WEEKLY_PERCENT),
            BudgetConfig::weeklyTokensFor(20000, 0),
        );
    }

    /**
     * PHP's "monday this week" is ISO-8601, so a Sunday belongs to the week that started six days
     * earlier. Getting this wrong would hand every user a fresh weekly budget on Sunday morning -
     * which is exactly the burst the limit exists to prevent.
     */
    public function testTheWeekStartsOnMondayAndASundayBelongsToTheWeekBefore(): void
    {
        self::assertSame(
            '2026-09-14',
            TokenUsageHandler::weekStart(new DateTimeImmutable('2026-09-17 13:45:00'))->format('Y-m-d'),
        );
        self::assertSame(
            '2026-09-14',
            TokenUsageHandler::weekStart(new DateTimeImmutable('2026-09-20 23:59:59'))->format('Y-m-d'),
        );
        self::assertSame(
            '2026-09-21',
            TokenUsageHandler::weekStart(new DateTimeImmutable('2026-09-21 00:00:00'))->format('Y-m-d'),
        );
    }

    public function testTheWeekStartsAtMidnight(): void
    {
        self::assertSame(
            '2026-09-14 00:00:00',
            TokenUsageHandler::weekStart(new DateTimeImmutable('2026-09-17 13:45:00'))->format('Y-m-d H:i:s'),
        );
    }

    public function testTheMonthStartsOnItsFirstDayAtMidnight(): void
    {
        self::assertSame(
            '2026-09-01 00:00:00',
            TokenUsageHandler::monthStart(new DateTimeImmutable('2026-09-30 23:00:00'))->format('Y-m-d H:i:s'),
        );
    }

    public function testWhatTheProfilePageIsToldWhenBothLimitsApply(): void
    {
        $status = $this->budgetStatus(monthly_limit: 20000, monthly_used: 5000, weekly_limit: 6000, weekly_used: 3000);

        self::assertSame(25, $status->monthlyPercentUsed());
        self::assertSame(50, $status->weeklyPercentUsed());
        self::assertSame(15000, $status->monthlyRemaining());
        self::assertSame(3000, $status->weeklyRemaining());
        self::assertFalse($status->isExhausted());
    }

    /**
     * Null and not zero when no weekly limit is configured: the page must be able to tell "nothing
     * of the week is used" from "there is no week to use up", and only the second one hides the bar.
     */
    public function testWithoutAWeeklyLimitTheWeeklyFiguresAreAbsent(): void
    {
        $status = $this->budgetStatus(monthly_limit: 20000, monthly_used: 5000, weekly_limit: null, weekly_used: 3000);

        self::assertNull($status->weeklyPercentUsed());
        self::assertNull($status->weeklyRemaining());
        self::assertFalse($status->isExhausted());
    }

    /**
     * A single request may overshoot, because the check reserves an estimate and the model's real
     * usage is booked afterwards. A bar past its own maximum reads as a bug, so it is capped.
     */
    public function testAnOvershootIsShownAsAFullBarRatherThanMoreThanFull(): void
    {
        $status = $this->budgetStatus(monthly_limit: 1000, monthly_used: 1400, weekly_limit: 300, weekly_used: 350);

        self::assertSame(100, $status->monthlyPercentUsed());
        self::assertSame(100, $status->weeklyPercentUsed());
        self::assertSame(0, $status->monthlyRemaining());
        self::assertSame(0, $status->weeklyRemaining());
        self::assertTrue($status->isExhausted());
    }

    public function testAnExhaustedWeekExhaustsTheUserAlthoughTheMonthHasRoomLeft(): void
    {
        $status = $this->budgetStatus(monthly_limit: 20000, monthly_used: 6000, weekly_limit: 6000, weekly_used: 6000);

        self::assertTrue($status->isExhausted());
        self::assertSame(14000, $status->monthlyRemaining());
    }

    private function budgetStatus(
        int $monthly_limit,
        int $monthly_used,
        ?int $weekly_limit,
        int $weekly_used,
    ): BudgetStatus {
        return new BudgetStatus(
            $monthly_limit,
            $monthly_used,
            $weekly_limit,
            $weekly_used,
            new DateTimeImmutable('2026-09-01 00:00:00'),
            new DateTimeImmutable('2026-09-14 00:00:00'),
        );
    }
}
