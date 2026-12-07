<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use DateTimeImmutable;
use ilDBInterface;

/**
 * Every figure the administration's *Token Verbrauch* tab shows above its two tables, and nothing
 * else: this class reads, aggregates and returns value objects. It draws nothing and it knows no
 * language variables - `AiConnect\Config\UsageDashboard` does that half.
 *
 * The split is not tidiness. The same numbers have to be printable from the command line
 * (`tests/Manual/usage_stats.php`), because an administration screen that disagrees with the
 * database is the one fault nobody can diagnose from inside the browser - and a query that only
 * exists inside a GUI method cannot be run from anywhere else.
 *
 * ## The one rule these queries follow
 *
 * Where a figure exists to explain a *budget*, it is computed exactly as the budget check computes
 * it: LLM usage only, the calendar month, the ISO week - see TokenUsageHandler. Where a figure
 * exists to explain a *bill*, every usage type is counted, embeddings included. Mixing the two up
 * is what made the monthly table disagree with the daily one for a year.
 */
final class UsageStatistics
{
    /**
     * The dimensions the distribution charts may group by. A whitelist rather than a column name
     * passed through: both values end up in the SQL text.
     */
    public const string BY_PLUGIN = 'plugin';
    public const string BY_MODEL = 'model';

    public function __construct(private readonly ilDBInterface $db) {}

    /**
     * What was spent between $from (inclusive) and $until (exclusive).
     */
    public function period(DateTimeImmutable $from, DateTimeImmutable $until): PeriodUsage
    {
        $table = arTokenUsage::TABLE_NAME;

        $res = $this->db->queryF(
            "SELECT usage_type,
                    COALESCE(SUM(input_tokens), 0) AS input_tokens,
                    COALESCE(SUM(output_tokens), 0) AS output_tokens,
                    COALESCE(SUM(total_tokens), 0) AS total_tokens,
                    COALESCE(SUM(requests), 0) AS requests,
                    COALESCE(SUM(image_count), 0) AS image_count,
                    COUNT(DISTINCT user_id) AS users
                FROM {$table}
                WHERE date >= %s AND date < %s
                GROUP BY usage_type",
            ['date', 'date'],
            [$from->format('Y-m-d'), $until->format('Y-m-d')],
        );

        $llm_input = $llm_output = $llm_total = $llm_requests = $llm_users = 0;
        $embedding_total = $embedding_requests = 0;
        $image_count = $image_requests = $image_users = $image_tokens = 0;

        while ($row = $this->db->fetchAssoc($res)) {
            if ($this->isImage((string) $row['usage_type'])) {
                $image_count += (int) $row['image_count'];
                $image_requests += (int) $row['requests'];
                $image_users += (int) $row['users'];
                $image_tokens += (int) $row['total_tokens'];
                continue;
            }

            if ($this->isEmbedding((string) $row['usage_type'])) {
                $embedding_total += (int) $row['total_tokens'];
                $embedding_requests += (int) $row['requests'];
                continue;
            }

            $llm_input += (int) $row['input_tokens'];
            $llm_output += (int) $row['output_tokens'];
            $llm_total += (int) $row['total_tokens'];
            $llm_requests += (int) $row['requests'];
            // Summed rather than maximised: with only 'LLM' written today there is one row, and a
            // second LLM-ish type later would be a slight over-count at worst, never a silent loss.
            $llm_users += (int) $row['users'];
        }

        return new PeriodUsage(
            $from,
            $until,
            $llm_input,
            $llm_output,
            $llm_total,
            $llm_requests,
            $llm_users,
            $embedding_total,
            $embedding_requests,
            $image_count,
            $image_requests,
            $image_users,
            $image_tokens,
        );
    }

    /**
     * The last $months months, oldest first, each with its LLM and its embedding total. Months
     * without a single row are included as zeros, because a gap in a bar chart has to be visible
     * as a gap rather than as a month that is missing from the axis.
     *
     * @return list<array{year:int, month:int, llm:int, embedding:int}>
     * @throws \DateMalformedStringException
     */
    public function monthlyHistory(DateTimeImmutable $now, int $months): array
    {
        $table = arTokenUsage::TABLE_NAME;
        $first = TokenUsageHandler::monthStart($now)->modify('-' . ($months - 1) . ' months');

        $res = $this->db->queryF(
            "SELECT YEAR(date) AS year, MONTH(date) AS month, usage_type,
                    COALESCE(SUM(total_tokens), 0) AS total_tokens
                FROM {$table}
                WHERE date >= %s
                GROUP BY YEAR(date), MONTH(date), usage_type",
            ['date'],
            [$first->format('Y-m-d')],
        );

        $totals = [];

        while ($row = $this->db->fetchAssoc($res)) {
            // Pictures are not in either series: the chart compares what asking costs with what
            // indexing costs, in tokens, and a picture is neither. period() counts them.
            if ($this->isImage((string) $row['usage_type'])) {
                continue;
            }

            $key = ((int) $row['year']) . '-' . ((int) $row['month']);
            $bucket = $this->isEmbedding((string) $row['usage_type']) ? 'embedding' : 'llm';

            $totals[$key][$bucket] = ($totals[$key][$bucket] ?? 0) + (int) $row['total_tokens'];
        }

        $history = [];

        for ($i = 0; $i < $months; $i++) {
            $month = $first->modify('+' . $i . ' months');
            $key = ((int) $month->format('Y')) . '-' . ((int) $month->format('n'));

            $history[] = [
                'year' => (int) $month->format('Y'),
                'month' => (int) $month->format('n'),
                'llm' => (int) ($totals[$key]['llm'] ?? 0),
                'embedding' => (int) ($totals[$key]['embedding'] ?? 0),
            ];
        }

        return $history;
    }

    /**
     * Who spent it: the totals per plugin or per model in [$from, $until), largest first.
     *
     * @param self::BY_* $dimension
     * @return list<array{name:string, llm:int, embedding:int, total:int}>
     */
    public function distribution(string $dimension, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        if (!in_array($dimension, [self::BY_PLUGIN, self::BY_MODEL], true)) {
            throw new \InvalidArgumentException('Unknown distribution dimension: ' . $dimension);
        }

        $table = arTokenUsage::TABLE_NAME;

        $res = $this->db->queryF(
            "SELECT {$dimension} AS name, usage_type,
                    COALESCE(SUM(total_tokens), 0) AS total_tokens
                FROM {$table}
                WHERE date >= %s AND date < %s
                GROUP BY {$dimension}, usage_type",
            ['date', 'date'],
            [$from->format('Y-m-d'), $until->format('Y-m-d')],
        );

        $rows = [];

        while ($row = $this->db->fetchAssoc($res)) {
            // Left out for the same reason as in monthlyHistory(): an image model spends pictures,
            // and as a slice of a token chart it would be an empty one.
            if ($this->isImage((string) $row['usage_type'])) {
                continue;
            }

            $name = (string) $row['name'];
            $total = (int) $row['total_tokens'];
            $bucket = $this->isEmbedding((string) $row['usage_type']) ? 'embedding' : 'llm';

            $rows[$name] ??= ['name' => $name, 'llm' => 0, 'embedding' => 0, 'total' => 0];
            $rows[$name][$bucket] += $total;
            $rows[$name]['total'] += $total;
        }

        usort($rows, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        return array_values($rows);
    }

    /**
     * How many users the two per-user limits are currently stopping.
     *
     * Both sums are taken the way the model adapter takes them - LLM only, the calendar month and
     * the ISO week - so that "3 users at their limit" means three users who will be refused, not
     * three users who look busy.
     *
     * @throws \DateMalformedStringException
     */
    public function budgetPressure(BudgetConfig $config, DateTimeImmutable $now): BudgetPressure
    {
        $monthly_limit = $config->monthlyBudgetTokens();
        $weekly_limit = $config->weeklyBudgetTokens();

        $month_start = TokenUsageHandler::monthStart($now);
        $monthly = $this->userTotals($month_start, $month_start->modify('+1 month'));

        $at_monthly = 0;
        $near_monthly = 0;

        if ($monthly_limit > 0) {
            $warning = $monthly_limit * BudgetPressure::WARNING_PERCENT / 100;

            foreach ($monthly as $used) {
                if ($used >= $monthly_limit) {
                    $at_monthly++;
                } elseif ($used >= $warning) {
                    $near_monthly++;
                }
            }
        } else {
            // A budget of 0 refuses everybody, whether they have spent anything or not. Counting
            // only those with usage would report "0 users at their limit" on an installation where
            // nothing works at all.
            $at_monthly = count($monthly);
        }

        $at_weekly = 0;

        if ($weekly_limit !== null && $weekly_limit > 0) {
            $week_start = TokenUsageHandler::weekStart($now);

            foreach ($this->userTotals($week_start, $week_start->modify('+7 days')) as $used) {
                if ($used >= $weekly_limit) {
                    $at_weekly++;
                }
            }
        }

        return new BudgetPressure(
            $monthly_limit,
            $weekly_limit,
            count($monthly),
            $at_monthly,
            $near_monthly,
            $at_weekly,
        );
    }

    /**
     * The per-request signals over the last $days days, or null when the log table does not exist
     * yet - an installation whose database step 10 has not run has nothing to say here, and an
     * empty panel would be read as "nothing ever went wrong".
     */
    public function requestSignals(DateTimeImmutable $now, int $days): ?RequestSignals
    {
        $table = arTokenUsageLog::TABLE_NAME;

        if (!$this->db->tableExists($table)) {
            return null;
        }

        $since = $now->modify('-' . $days . ' days')->setTime(0, 0, 0);

        $res = $this->db->queryF(
            "SELECT COUNT(*) AS requests,
                    COALESCE(SUM(CASE WHEN finish_reason = 'length' THEN 1 ELSE 0 END), 0) AS truncated,
                    COALESCE(SUM(rounds), 0) AS rounds,
                    COALESCE(SUM(CASE WHEN tool_calls > 0 THEN 1 ELSE 0 END), 0) AS with_tool_calls,
                    COALESCE(SUM(tool_calls), 0) AS tool_calls,
                    COALESCE(SUM(thinking_tokens), 0) AS thinking_tokens,
                    COALESCE(SUM(output_tokens), 0) AS output_tokens
                FROM {$table}
                WHERE ts >= %s AND usage_type <> %s",
            // Picture requests are left out: every signal here - cut-off answers, rounds, tool
            // calls - describes a conversation, and a picture request would only dilute the shares.
            ['timestamp', 'text'],
            [$since->format('Y-m-d H:i:s'), TokenUsageHandler::USAGE_TYPE_IMAGE],
        );

        $row = $this->db->fetchAssoc($res) ?: [];

        return new RequestSignals(
            (int) ($row['requests'] ?? 0),
            (int) ($row['truncated'] ?? 0),
            (int) ($row['rounds'] ?? 0),
            (int) ($row['with_tool_calls'] ?? 0),
            (int) ($row['tool_calls'] ?? 0),
            (int) ($row['thinking_tokens'] ?? 0),
            (int) ($row['output_tokens'] ?? 0),
            $days,
        );
    }

    /**
     * LLM tokens per user in [$from, $until) - the sum TokenUsageHandler::sumUserTokens() takes,
     * for everybody at once instead of for one user.
     *
     * @return array<int, int> user id => tokens
     */
    private function userTotals(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $table = arTokenUsage::TABLE_NAME;

        $res = $this->db->queryF(
            "SELECT user_id, COALESCE(SUM(total_tokens), 0) AS used_tokens
                FROM {$table}
                WHERE usage_type = 'LLM' AND date >= %s AND date < %s
                GROUP BY user_id",
            ['date', 'date'],
            [$from->format('Y-m-d'), $until->format('Y-m-d')],
        );

        $totals = [];

        while ($row = $this->db->fetchAssoc($res)) {
            $totals[(int) $row['user_id']] = (int) $row['used_tokens'];
        }

        return $totals;
    }

    /**
     * Where the installation stands with generated pictures this month: how many, by how many
     * people, and how many of them are at their limit.
     *
     * The limit comes from `ImageGenerationConfig` and the sums use the same `WHERE` as
     * `TokenUsageHandler::userImagesThisMonth()`, which is what `ImageGenerator::generate()` refuses
     * on - a count that disagrees with the refusal it predicts is worse than no count.
     *
     * @return array{images:int, users:int, at_limit:int, limit:int}
     * @throws \DateMalformedStringException
     */
    public function imagePressure(int $monthly_limit, DateTimeImmutable $now): array
    {
        $table = arTokenUsage::TABLE_NAME;
        $month_start = TokenUsageHandler::monthStart($now);

        $res = $this->db->queryF(
            "SELECT user_id, COALESCE(SUM(image_count), 0) AS images
                FROM {$table}
                WHERE usage_type = %s AND date >= %s AND date < %s
                GROUP BY user_id",
            ['text', 'date', 'date'],
            [
                TokenUsageHandler::USAGE_TYPE_IMAGE,
                $month_start->format('Y-m-d'),
                $month_start->modify('+1 month')->format('Y-m-d'),
            ],
        );

        $images = 0;
        $users = 0;
        $at_limit = 0;

        while ($row = $this->db->fetchAssoc($res)) {
            $used = (int) $row['images'];
            $images += $used;
            $users++;

            if ($used >= $monthly_limit) {
                $at_limit++;
            }
        }

        return ['images' => $images, 'users' => $users, 'at_limit' => $at_limit, 'limit' => $monthly_limit];
    }

    private function isImage(string $usage_type): bool
    {
        return strcasecmp($usage_type, TokenUsageHandler::USAGE_TYPE_IMAGE) === 0;
    }

    private function isEmbedding(string $usage_type): bool
    {
        return strcasecmp($usage_type, 'Embedding') === 0;
    }
}
