<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use ilSetting;

/**
 * The one place that turns the administration's settings into the token limits a user is checked
 * against.
 *
 * It exists because the same three numbers are now needed in three places - the model adapter that
 * refuses a request, the configuration form that writes them, and the profile page that shows the
 * user how much is left - and a limit that is computed differently in any one of them is a limit
 * nobody can explain.
 *
 * The weekly limit is deliberately **not** a number of its own but a percentage of the monthly
 * budget. Its purpose is to spread the month, so it has to follow the monthly budget when an
 * administrator changes it; a second absolute figure would silently drift out of step with the
 * first and would have to be re-checked by hand after every change.
 */
final class BudgetConfig
{
    public const string SETTING_MONTHLY_BUDGET = 'monthly_token_budget';
    public const string SETTING_WEEKLY_ACTIVE = 'weekly_token_budget_active';
    public const string SETTING_WEEKLY_PERCENT = 'weekly_token_budget_percent';

    /**
     * The value the configuration form offers on an installation that has never saved it. The
     * model adapter used to fall back to 10000 while the form showed 20000, so an administrator
     * who had never pressed Save was told one figure and got another; both now read this one.
     */
    public const int DEFAULT_MONTHLY_BUDGET = 20000;

    /**
     * A month is a little over four weeks, so an even split is roughly 25%. The default is
     * deliberately a bit above that: it still spreads the month, but it leaves room for one week
     * that is busier than the rest without blocking anybody.
     */
    public const int DEFAULT_WEEKLY_PERCENT = 30;

    public const int MIN_WEEKLY_PERCENT = 1;
    public const int MAX_WEEKLY_PERCENT = 100;

    public function __construct(private readonly ilSetting $settings) {}

    /**
     * The per-user monthly budget. 0 or less means "no requests at all" - that is how
     * TokenUsageHandler::hasMonthlyBudget() has always read it, and nothing here changes it.
     */
    public function monthlyBudgetTokens(): int
    {
        return (int) $this->settings->get(
            self::SETTING_MONTHLY_BUDGET,
            (string) self::DEFAULT_MONTHLY_BUDGET,
        );
    }

    public function isWeeklyBudgetActive(): bool
    {
        return $this->settings->get(self::SETTING_WEEKLY_ACTIVE, '0') === '1';
    }

    public function weeklyBudgetPercent(): int
    {
        $percent = (int) $this->settings->get(
            self::SETTING_WEEKLY_PERCENT,
            (string) self::DEFAULT_WEEKLY_PERCENT,
        );

        return max(self::MIN_WEEKLY_PERCENT, min(self::MAX_WEEKLY_PERCENT, $percent));
    }

    /**
     * The per-user weekly budget in tokens, or null when no weekly limit applies.
     *
     * Null - not 0 - is the answer when the limit is switched off, because 0 means "nothing may be
     * spent" everywhere else in this class and the two must not be confused. A monthly budget of 0
     * also yields null: the monthly check already refuses everything, and a weekly limit of 0 on
     * top of it would only produce a second, more confusing message.
     *
     * The percentage is rounded up, so a small budget with a small percentage still leaves at
     * least one token per week rather than silently blocking the whole month.
     */
    public function weeklyBudgetTokens(): ?int
    {
        if (!$this->isWeeklyBudgetActive()) {
            return null;
        }

        return self::weeklyTokensFor($this->monthlyBudgetTokens(), $this->weeklyBudgetPercent());
    }

    /**
     * The percentage arithmetic on its own, so that it can be exercised without an ilSetting - and
     * so that it is one place rather than one per caller.
     *
     * Rounded up: a small budget with a small percentage should still leave at least one token per
     * week rather than silently blocking the whole month.
     */
    public static function weeklyTokensFor(int $monthly_budget_tokens, int $percent): ?int
    {
        if ($monthly_budget_tokens <= 0) {
            return null;
        }

        $percent = max(self::MIN_WEEKLY_PERCENT, min(self::MAX_WEEKLY_PERCENT, $percent));

        return (int) ceil($monthly_budget_tokens * $percent / 100);
    }
}
