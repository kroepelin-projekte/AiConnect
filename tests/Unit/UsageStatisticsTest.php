<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Usage\BudgetPressure;
use AiConnect\Usage\PeriodUsage;
use AiConnect\Usage\RequestSignals;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic behind the key figures on the *Token Verbrauch* tab - the part that can be
 * checked without a database.
 *
 * The queries that fill these value objects need rows in kpg_aico_token_usage and
 * kpg_aico_token_usage_log and belong to `tests/Manual/usage_stats.php`. What is checked here is
 * everything that turns those sums into a sentence on the screen, because that is where a figure
 * goes wrong in a way nobody notices: a percentage against a month with no usage, an average over
 * no users, a "0 %" that really means "not reported".
 */
final class UsageStatisticsTest extends TestCase
{
    private function usage(int $llm, int $embedding, int $requests = 0, int $users = 0): PeriodUsage
    {
        return new PeriodUsage(
            new DateTimeImmutable('2026-09-01'),
            new DateTimeImmutable('2026-10-01'),
            0,
            0,
            $llm,
            $requests,
            $users,
            $embedding,
            0,
        );
    }

    public function testTheTotalCountsBothKindsOfUsage(): void
    {
        self::assertSame(1133452, $this->usage(342081, 791371)->total());
    }

    /**
     * The fault this whole change started from: the monthly table showed 342.081 for a month in
     * which 1.133.452 tokens were spent, because it counted LLM usage only.
     */
    public function testTheEmbeddingHalfIsNotSilentlyDropped(): void
    {
        $usage = $this->usage(342081, 791371);

        self::assertNotSame($usage->llm_total, $usage->total());
    }

    public function testAChangeAgainstAMonthWithNoUsageIsNotAPercentage(): void
    {
        self::assertNull(PeriodUsage::change(500, 0));
        self::assertNull(PeriodUsage::change(0, 0));
    }

    public function testAChangeIsSignedAndRelativeToTheEarlierMonth(): void
    {
        self::assertSame(100.0, PeriodUsage::change(200, 100));
        self::assertSame(-50.0, PeriodUsage::change(50, 100));
        self::assertSame(0.0, PeriodUsage::change(100, 100));
    }

    /**
     * Averages over nothing are 0 rather than a division by zero: a month in which nobody asked
     * anything must still render.
     */
    public function testAveragesOverNobodyAreZeroRatherThanAnError(): void
    {
        $empty = $this->usage(0, 0);

        self::assertSame(0, $empty->tokensPerUser());
        self::assertSame(0, $empty->tokensPerRequest());
        self::assertTrue($empty->isEmpty());
    }

    public function testAveragesUseTheLlmHalfOnly(): void
    {
        // Embedding tokens are never charged to a user, so counting them into "per user" would
        // make the harvester look like somebody's conversation.
        $usage = $this->usage(1000, 999000, requests: 4, users: 2);

        self::assertSame(500, $usage->tokensPerUser());
        self::assertSame(250, $usage->tokensPerRequest());
    }

    public function testNobodyIsBlockedWhenNobodyIsAtALimit(): void
    {
        $pressure = new BudgetPressure(20000, 6000, 12, 0, 3, 0);

        self::assertFalse($pressure->anybodyBlocked());
    }

    public function testTheWeeklyLimitBlocksOnItsOwn(): void
    {
        // The two gates are not interchangeable: a user can be well inside the month and still be
        // refused for the week.
        $pressure = new BudgetPressure(20000, 6000, 12, 0, 0, 1);

        self::assertTrue($pressure->anybodyBlocked());
    }

    public function testRequestSignalsAreSharesOfTheRequestsTheyCount(): void
    {
        $signals = new RequestSignals(
            requests: 200,
            truncated: 10,
            rounds: 360,
            with_tool_calls: 80,
            tool_calls: 140,
            thinking_tokens: 0,
            output_tokens: 50000,
            days: 30,
        );

        self::assertSame(5.0, $signals->truncatedPercent());
        self::assertSame(1.8, $signals->roundsPerRequest());
        self::assertSame(40.0, $signals->toolCallPercent());
    }

    /**
     * A model without a thinking mode reports no thinking tokens at all. Showing "0 %" would read
     * as "it thought about nothing"; null lets the screen say that nobody reported any.
     */
    public function testUnreportedThinkingTokensAreNotZeroPercent(): void
    {
        $signals = new RequestSignals(10, 0, 10, 0, 0, 0, 5000, 30);

        self::assertNull($signals->thinkingPercent());

        $thinking = new RequestSignals(10, 0, 10, 0, 0, 1000, 5000, 30);

        self::assertSame(20.0, $thinking->thinkingPercent());
    }

    public function testAnEmptyLogWindowDividesByNothing(): void
    {
        $signals = new RequestSignals(0, 0, 0, 0, 0, 0, 0, 30);

        self::assertTrue($signals->isEmpty());
        self::assertSame(0.0, $signals->truncatedPercent());
        self::assertSame(0.0, $signals->roundsPerRequest());
        self::assertSame(0.0, $signals->toolCallPercent());
    }
}
