<?php

declare(strict_types=1);

namespace AiConnect\Usage;

/**
 * How many people the budgets are currently stopping, and how many are about to be stopped.
 *
 * This is the figure an administration screen cannot derive from anything else it shows: the usage
 * tables say what was spent, never whether the next question gets an answer. A user whose budget
 * is gone gets a refusal from `Model::assertUserBudget()` and, unless they look at their own
 * profile page, no explanation at all - so the count of them belongs where the budget is
 * configured.
 *
 * The counts are computed from exactly the sums the model adapter checks against
 * (LLM tokens only, the ISO week, the calendar month), because a warning that disagrees with the
 * refusal it predicts is worse than none.
 */
final readonly class BudgetPressure
{
    /**
     * @param int      $monthly_limit  Per-user monthly budget in tokens; 0 or less means nothing may be spent.
     * @param int|null $weekly_limit   Per-user weekly budget, or null when no weekly limit is configured.
     * @param int      $active_users   Users who spent any LLM tokens this month.
     * @param int      $at_monthly     Users whose monthly budget is used up.
     * @param int      $near_monthly   Users at or above the warning share of the monthly budget, but not yet at it.
     * @param int      $at_weekly      Users whose weekly budget is used up, or 0 when no weekly limit applies.
     */
    public function __construct(
        public int $monthly_limit,
        public ?int $weekly_limit,
        public int $active_users,
        public int $at_monthly,
        public int $near_monthly,
        public int $at_weekly,
    ) {}

    /**
     * The share of the budget from which a user is counted as "nearly out". Not a setting: it is a
     * reading aid on one screen, not a rule anything is decided by.
     */
    public const int WARNING_PERCENT = 80;

    /**
     * True when at least one user's next request would be refused.
     */
    public function anybodyBlocked(): bool
    {
        return $this->at_monthly > 0 || $this->at_weekly > 0;
    }
}
