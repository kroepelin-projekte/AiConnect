<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills $argv from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?history+24` would be a command line argument. Without this guard the whole script would be
// reachable, as root, by anybody who knows the URL - and it prints who spends how much.
//
// A web server rule (see tests/.htaccess) says the same thing, but only on Apache and only while
// that file is in place. This one holds everywhere.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * The key figures of the *Token Verbrauch* tab, from the command line.
 *
 * It exists for one reason: the figures above the two usage tables are *derived*, and when one of
 * them looks wrong the question is always whether the arithmetic is wrong or the data is. This
 * prints the same numbers the tab draws, from the same class, next to the raw sums they are built
 * from - so the answer takes one command rather than a database session.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/usage_stats.php <command>
 *
 * Commands:
 *
 *   summary [<months_back>]  the running month against the one before it, the budget pressure and
 *                            the request signals - everything the tab shows, in one screen.
 *                            <months_back> moves the whole comparison into the past
 *   history [<months>]       one line per month, LLM and embedding apart, as the bar chart draws
 *                            them. This is the one to run against the monthly table: the totals of
 *                            both columns must equal that table's "Gesamt Tokens"
 *   plugins [<months_back>]  the running month per plugin
 *   models [<months_back>]   the running month per model
 *   budget                   how many users are at their limit, and what the limits are
 *   signals [<days>]         truncated answers, rounds per request, tool calls, thinking tokens
 */

use AiConnect\Usage\BudgetConfig;
use AiConnect\Usage\BudgetPressure;
use AiConnect\Usage\PeriodUsage;
use AiConnect\Usage\TokenUsageHandler;
use AiConnect\Usage\UsageStatistics;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

$statistics = new UsageStatistics($DIC->database());
$config = new BudgetConfig(ilAiConnectPlugin::getSettings());

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'summary';

$tokens = static fn(int $value): string => number_format($value, 0, ',', '.');

$change = static function (int $now, int $before) use ($tokens): string {
    $percent = PeriodUsage::change($now, $before);

    return $percent === null
        ? sprintf('%14s  (nothing before)', $tokens($now))
        : sprintf('%14s  (%+.1f %% vs. previous)', $tokens($now), $percent);
};

$now = date_create_immutable();

/** Shifts "now" back by whole months, so a comparison can be checked against a month that is over. */
$shift = static function (array $arguments) use ($now): \DateTimeImmutable {
    $months_back = (int) ($arguments[0] ?? 0);

    return $months_back > 0 ? $now->modify('-' . $months_back . ' months') : $now;
};

switch ($command) {
    case 'summary':
        $reference = $shift($arguments);
        $month_start = TokenUsageHandler::monthStart($reference);
        $previous_start = $month_start->modify('-1 month');

        $current = $statistics->period($month_start, $month_start->modify('+1 month'));
        $previous = $statistics->period($previous_start, $month_start);

        printf("month %s\n", $month_start->format('Y-m'));
        printf("  total tokens      %s\n", $change($current->total(), $previous->total()));
        printf("    LLM             %s\n", $change($current->llm_total, $previous->llm_total));
        printf("    embedding       %s\n", $change($current->embedding_total, $previous->embedding_total));
        printf("  LLM input/output  %14s / %s\n", $tokens($current->llm_input), $tokens($current->llm_output));
        printf("  LLM requests      %14s\n", $tokens($current->llm_requests));
        printf("  active users      %14s\n", $tokens($current->llm_users));
        printf("  per active user   %14s\n", $tokens($current->tokensPerUser()));
        printf("  per request       %14s\n", $tokens($current->tokensPerRequest()));

        printf("\n");
        // fall through to the budget and the signals: the summary is meant to be one screen.
        $arguments = [];
        // no break

    case 'budget':
        $pressure = $statistics->budgetPressure($config, $now);

        printf("budgets (this month, LLM tokens only - embeddings are never charged to a user)\n");
        printf("  monthly budget per user   %s\n", $tokens($pressure->monthly_limit));
        printf(
            "  weekly limit per user     %s\n",
            $pressure->weekly_limit === null
                ? 'not active'
                : $tokens($pressure->weekly_limit) . ' (' . $config->weeklyBudgetPercent() . ' %)',
        );
        printf("  users with usage          %d\n", $pressure->active_users);
        printf("  at their monthly limit    %d\n", $pressure->at_monthly);
        printf("  above %d %% of it          %d\n", BudgetPressure::WARNING_PERCENT, $pressure->near_monthly);
        printf("  at their weekly limit     %d\n", $pressure->at_weekly);
        printf(
            "  next request              %s\n\n",
            $pressure->anybodyBlocked() ? 'would be REFUSED for at least one user' : 'is allowed for everybody',
        );

        if ($command === 'budget') {
            break;
        }
        // no break

    case 'signals':
        $days = (int) ($arguments[0] ?? 30);
        $signals = $statistics->requestSignals($now, $days > 0 ? $days : 30);

        if ($signals === null) {
            printf("request log: table does not exist - run the plugin's database update\n");
            break;
        }

        printf("request log, last %d days\n", $signals->days);

        if ($signals->isEmpty()) {
            printf("  no LLM requests logged\n");
            break;
        }

        printf("  requests            %s\n", $tokens($signals->requests));
        printf(
            "  truncated answers   %s (%.1f %%)\n",
            $tokens($signals->truncated),
            $signals->truncatedPercent(),
        );
        printf("  rounds per request  %.2f\n", $signals->roundsPerRequest());
        printf(
            "  with tool calls     %s (%.1f %%), %s calls in total\n",
            $tokens($signals->with_tool_calls),
            $signals->toolCallPercent(),
            $tokens($signals->tool_calls),
        );
        printf(
            "  thinking tokens     %s\n",
            $signals->thinkingPercent() === null
                ? 'not reported by any model'
                : sprintf('%s (%.1f %% of the output)', $tokens($signals->thinking_tokens), $signals->thinkingPercent()),
        );
        break;

    case 'history':
        $months = max(1, (int) ($arguments[0] ?? 12));

        printf("%-9s %14s %14s %14s\n", 'month', 'LLM', 'embedding', 'total');

        $llm_sum = $embedding_sum = 0;

        foreach ($statistics->monthlyHistory($now, $months) as $month) {
            $llm_sum += $month['llm'];
            $embedding_sum += $month['embedding'];

            printf(
                "%04d-%02d   %14s %14s %14s\n",
                $month['year'],
                $month['month'],
                $tokens($month['llm']),
                $tokens($month['embedding']),
                $tokens($month['llm'] + $month['embedding']),
            );
        }

        printf(
            "%-9s %14s %14s %14s\n",
            'sum',
            $tokens($llm_sum),
            $tokens($embedding_sum),
            $tokens($llm_sum + $embedding_sum),
        );
        break;

    case 'plugins':
    case 'models':
        $reference = $shift($arguments);
        $month_start = TokenUsageHandler::monthStart($reference);
        $dimension = $command === 'plugins' ? UsageStatistics::BY_PLUGIN : UsageStatistics::BY_MODEL;

        printf("%s, %s\n", $dimension, $month_start->format('Y-m'));
        printf("%-42s %14s %14s %14s\n", $dimension, 'LLM', 'embedding', 'total');

        foreach ($statistics->distribution($dimension, $month_start, $month_start->modify('+1 month')) as $row) {
            printf(
                "%-42s %14s %14s %14s\n",
                $row['name'],
                $tokens($row['llm']),
                $tokens($row['embedding']),
                $tokens($row['total']),
            );
        }
        break;

    default:
        printf("Unknown command '%s'. See the file header for the list.\n", $command);
        exit(1);
}
