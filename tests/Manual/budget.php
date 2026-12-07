<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills `$argv` from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?weekly+off` would be a command line argument. Without this guard the whole script would be
// reachable, as root, by anybody who knows the URL - and this one *writes settings*.
//
// A web server rule (see tests/.htaccess) says the same thing, but only on Apache and only while
// that file is in place. This one holds everywhere.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * The per-user token budgets from the command line: what is stored, what follows from it, and how
 * much of it one user has spent.
 *
 * It exists because the profile page and the configuration form both *derive* their numbers, and
 * when a bar does not show up the question is always the same - is the setting actually stored, or
 * is it the reading of it? This prints the stored strings and the derived values side by side, so
 * the answer takes one command rather than a database session.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/budget.php <command>
 *
 * Commands:
 *
 *   show                  the stored settings and the limits that follow from them
 *   status <login|id> ... what one user has spent this month and this week, against those limits
 *   weekly <1-100|off>    switch the weekly limit on at that percentage, or off - the same two
 *                         settings the configuration form writes, for when the question is whether
 *                         the form or the reading of it is at fault
 */

use AiConnect\Usage\BudgetConfig;
use AiConnect\Usage\TokenUsageHandler;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

$settings = ilAiConnectPlugin::getSettings();
$config = new BudgetConfig($settings);
$handler = new TokenUsageHandler();

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'show';

$tokens = static fn(?int $value): string => $value === null
    ? '-'
    : number_format($value, 0, ',', '.') . ' tokens';

switch ($command) {
    case 'show':
        // The raw strings first and the derived values after, because they are what tells the two
        // possible faults apart: a setting that was never written looks different from one that is
        // written and read back wrongly.
        printf("stored settings\n");
        foreach ([
            BudgetConfig::SETTING_MONTHLY_BUDGET,
            BudgetConfig::SETTING_WEEKLY_ACTIVE,
            BudgetConfig::SETTING_WEEKLY_PERCENT,
        ] as $key) {
            $raw = $settings->get($key);
            printf("  %-28s %s\n", $key, $raw === null ? '(never saved)' : "'" . $raw . "'");
        }

        $weekly = $config->weeklyBudgetTokens();

        printf("\nwhat follows from them\n");
        printf("  monthly budget per user      %s\n", $tokens($config->monthlyBudgetTokens()));
        printf("  weekly limit active          %s\n", $config->isWeeklyBudgetActive() ? 'yes' : 'no');
        printf("  weekly share                 %d%%\n", $config->weeklyBudgetPercent());
        printf("  weekly budget per user       %s\n", $tokens($weekly));

        if ($weekly === null) {
            printf(
                "\nThe profile page shows one bar, for the month: there is no weekly limit to draw.\n"
                . "Tick 'Zusätzliches Wochenlimit pro Benutzer' in the plugin configuration, or run\n"
                . "  budget.php weekly 30\n",
            );
        } else {
            printf("\nThe profile page shows two bars: the week on the left, the month on the right.\n");
        }
        break;

    case 'status':
        if ($arguments === []) {
            exit("Usage: status <login|user_id> [<login|user_id> ...]\n");
        }

        $now = date_create_immutable();

        foreach ($arguments as $who) {
            $user_id = ctype_digit($who) ? (int) $who : (int) ilObjUser::_lookupId($who);

            if ($user_id <= 0) {
                printf("%-20s unknown user\n", $who);
                continue;
            }

            $status = $handler->budgetStatusFor($now, $user_id, $config);

            printf(
                "%s (id %d)\n",
                ilObjUser::_lookupLogin($user_id) ?: $who,
                $user_id,
            );
            printf(
                "  month  %s  %s of %s used, %s left (%d%%)\n",
                $status->month_start->format('Y-m-d'),
                $tokens($status->monthly_used),
                $tokens($status->monthly_limit),
                $tokens($status->monthlyRemaining()),
                $status->monthlyPercentUsed(),
            );

            if ($status->weekly_limit === null) {
                printf("  week   no weekly limit configured\n");
            } else {
                printf(
                    "  week   %s  %s of %s used, %s left (%d%%)\n",
                    $status->week_start->format('Y-m-d'),
                    $tokens($status->weekly_used),
                    $tokens($status->weekly_limit),
                    $tokens((int) $status->weeklyRemaining()),
                    (int) $status->weeklyPercentUsed(),
                );
            }

            printf("  next request %s\n\n", $status->isExhausted() ? 'would be REFUSED' : 'is allowed');
        }
        break;

    case 'weekly':
        $value = array_shift($arguments);

        if ($value === null) {
            exit("Usage: weekly <1-100|off>\n");
        }

        if ($value === 'off') {
            $settings->set(BudgetConfig::SETTING_WEEKLY_ACTIVE, '0');
            printf("Weekly limit switched off. The stored percentage is kept.\n");
            break;
        }

        $percent = (int) $value;

        if ($percent < BudgetConfig::MIN_WEEKLY_PERCENT || $percent > BudgetConfig::MAX_WEEKLY_PERCENT) {
            exit(sprintf(
                "The share has to be between %d and %d percent.\n",
                BudgetConfig::MIN_WEEKLY_PERCENT,
                BudgetConfig::MAX_WEEKLY_PERCENT,
            ));
        }

        $settings->set(BudgetConfig::SETTING_WEEKLY_ACTIVE, '1');
        $settings->set(BudgetConfig::SETTING_WEEKLY_PERCENT, (string) $percent);

        printf(
            "Weekly limit switched on at %d%% of %s, which is %s per week.\n",
            $percent,
            $tokens($config->monthlyBudgetTokens()),
            $tokens(BudgetConfig::weeklyTokensFor($config->monthlyBudgetTokens(), $percent)),
        );
        break;

    default:
        exit("Unknown command '{$command}'. Known: show, status, weekly.\n");
}
