<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use AiConnect\PluginIdentity;
use DateTimeImmutable;

class TokenUsageHandler
{
    /**
     * The usage type of a generated picture. Its rows count pictures in `image_count` and carry
     * tokens only where the platform reports any - many report none - and none of the token gates
     * below sees them, because every one of those filters on 'LLM'.
     */
    public const string USAGE_TYPE_IMAGE = 'Image';

    /**
     * Determines if a user has a sufficient monthly budget remaining, taking into account tokens
     * already used and planned for future actions.
     *
     * @param DateTimeImmutable $now The current date and time.
     * @param int $user_id The ID of the user whose budget is being checked.
     * @param int $monthly_budget_tokens The total token budget available to the user for the month.
     * @return bool True if the user has enough budget remaining; false otherwise.
     * @throws \DateMalformedStringException
     */
    public function hasMonthlyBudget(
        DateTimeImmutable $now,
        int $user_id,
        int $monthly_budget_tokens,
        array $messages,
        int $planned_output_tokens,
    ): bool {
        if ($monthly_budget_tokens <= 0) {
            return false;
        }

        $month_start = self::monthStart($now);
        $used_tokens = $this->sumUserTokens($user_id, $month_start, $month_start->modify('+1 month'));

        return ($used_tokens + $this->estimatePlannedTokens($messages, $planned_output_tokens))
            <= $monthly_budget_tokens;
    }

    /**
     * The weekly counterpart of hasMonthlyBudget(), against the current ISO week.
     *
     * It is a second gate, never a replacement: a request has to pass both. Its only purpose is to
     * stop one busy afternoon from spending the whole month, so the week it counts is the calendar
     * week Monday 00:00 to Sunday 24:00 - a period a user can see coming to an end and can plan
     * around, unlike a rolling window that resets at no visible moment.
     *
     * @param list<array{role?:string, content?:string}> $messages
     * @throws \DateMalformedStringException
     */
    public function hasWeeklyBudget(
        DateTimeImmutable $now,
        int $user_id,
        int $weekly_budget_tokens,
        array $messages,
        int $planned_output_tokens,
    ): bool {
        if ($weekly_budget_tokens <= 0) {
            return false;
        }

        $week_start = self::weekStart($now);
        $used_tokens = $this->sumUserTokens($user_id, $week_start, $week_start->modify('+7 days'));

        return ($used_tokens + $this->estimatePlannedTokens($messages, $planned_output_tokens))
            <= $weekly_budget_tokens;
    }

    /**
     * Everything the profile page needs in one read: both limits and both current sums.
     *
     * The limits come from BudgetConfig rather than from the caller, so the figure a user is shown
     * is computed by the same code that refuses their next request.
     *
     * @throws \DateMalformedStringException
     */
    public function budgetStatusFor(
        DateTimeImmutable $now,
        int $user_id,
        BudgetConfig $config,
    ): BudgetStatus {
        $month_start = self::monthStart($now);
        $week_start = self::weekStart($now);

        return new BudgetStatus(
            $config->monthlyBudgetTokens(),
            $this->sumUserTokens($user_id, $month_start, $month_start->modify('+1 month')),
            $config->weeklyBudgetTokens(),
            $this->sumUserTokens($user_id, $week_start, $week_start->modify('+7 days')),
            $month_start,
            $week_start,
        );
    }

    /**
     * The first moment of the month $now falls into.
     *
     * @throws \DateMalformedStringException
     */
    public static function monthStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('first day of this month')->setTime(0, 0, 0);
    }

    /**
     * The Monday of the ISO week $now falls into. PHP's "monday this week" is ISO-8601, so a
     * Sunday belongs to the week that started six days earlier, not to the one starting tomorrow.
     *
     * @throws \DateMalformedStringException
     */
    public static function weekStart(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('monday this week')->setTime(0, 0, 0);
    }

    /**
     * Sum of the LLM tokens one user spent in [$from, $until).
     *
     * Embedding usage is excluded on purpose, exactly as the monthly check has always done: it is
     * booked against whoever happened to trigger the harvester, and charging a user for indexing
     * they never asked for would empty their budget without a single question asked.
     *
     * @throws \DateMalformedStringException
     */
    private function sumUserTokens(
        int $user_id,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): int {
        global $DIC;
        $db = $DIC->database();

        $table_name = arTokenUsage::TABLE_NAME;

        $res = $db->queryF(
            "SELECT COALESCE(SUM(total_tokens), 0) AS used_tokens
                FROM {$table_name}
                WHERE user_id = %s
                    AND usage_type = 'LLM'
                    AND date >= %s
                    AND date < %s",
            ['integer', 'date', 'date'],
            [
                $user_id,
                $from->format('Y-m-d'),
                $until->format('Y-m-d'),
            ],
        );

        $row = $db->fetchAssoc($res);

        return (int) ($row['used_tokens'] ?? 0);
    }

    /**
     * What one request may cost at most: the estimated input plus the output the caller reserved.
     *
     * @param list<array{role?:string, content?:string}> $messages
     */
    private function estimatePlannedTokens(array $messages, int $planned_output_tokens): int
    {
        return max(
            0,
            $this->estimateTokensFromMessages($messages) + max(0, $planned_output_tokens),
        );
    }

    /**
     * Checks if the global monthly token limit has been reached.
     *
     * @param DateTimeImmutable $now The current date and time.
     * @param int $monthly_budget_tokens The maximum number of tokens allowed per month.
     * @return bool Returns true if the token usage is within the monthly budget, false otherwise.
     * @throws \DateMalformedStringException
     */
    public function isGlobalMonthlyTokenLimitReached(
        DateTimeImmutable $now,
        int $monthly_budget_tokens,
    ): bool {
        if ($monthly_budget_tokens <= 0) {
            return false;
        }

        $month_start = self::monthStart($now);
        $next_month_start = $month_start->modify('+1 month');

        global $DIC;
        $db = $DIC->database();

        $table_name = arTokenUsage::TABLE_NAME;

        $res = $db->queryF(
            "SELECT COALESCE(SUM(total_tokens), 0) AS used_tokens
                FROM {$table_name}
                WHERE date >= %s
                    AND date < %s
                    AND usage_type = 'LLM'",
            ['date', 'date'],
            [
                $month_start->format('Y-m-d'),
                $next_month_start->format('Y-m-d'),
            ],
        );

        $row = $db->fetchAssoc($res);
        $used_tokens = (int) ($row['used_tokens'] ?? 0);

        return $used_tokens <= $monthly_budget_tokens;
    }

    /**
     * Saves the token usage record for a given date, plugin, model, and user.
     *
     * If a record does not yet exist for the specified parameters, a new record
     * is created and initialized with default values. Otherwise, the existing
     * record is updated with the new token usage data.
     *
     * @param DateTimeImmutable $date The date associated with the token usage.
     * @param PluginIdentity $plugin_identity The identity of the plugin making the request.
     * @param string $model The model related to the token usage.
     * @param int $user_id The ID of the user associated with the token usage.
     * @param int $image_count Pictures generated by this request; 0 for everything but images.
     */
    public function saveTokenUsage(
        DateTimeImmutable $date,
        PluginIdentity $plugin_identity,
        string $model,
        int $user_id,
        int $input_tokens,
        int $output_tokens,
        int $total_tokens,
        string $usage_type = 'LLM',
        int $image_count = 0,
    ): void {
        $date = $date->format('Y-m-d');

        $token_usage_record = arTokenUsage::where([
            'date' => $date,
            'plugin' => $plugin_identity->name,
            'model' => $model,
            'user_id' => $user_id,
        ])->first();

        if (!$token_usage_record instanceof arTokenUsage) {
            $token_usage_record = new arTokenUsage();
            $token_usage_record
                ->setDate($date)
                ->setPlugin($plugin_identity->name)
                ->setModel($model)
                ->setUserId($user_id)
                ->setRequests(0)
                ->setInputTokens(0)
                ->setOutputTokens(0)
                ->setTotalTokens(0)
                ->setImageCount(0)
                ->setUsageType($usage_type);
        }

        $token_usage_record
            ->setRequests($token_usage_record->getRequests() + 1)
            ->setInputTokens($token_usage_record->getInputTokens() + $input_tokens)
            ->setOutputTokens($token_usage_record->getOutputTokens() + $output_tokens)
            ->setTotalTokens($token_usage_record->getTotalTokens() + $total_tokens)
            ->setImageCount($token_usage_record->getImageCount() + $image_count)
            ->store();
    }

    /**
     * Logs one row of detail per request - the granularity arTokenUsage's daily rollup throws
     * away: how many API rounds a tool-calling loop needed, how many tool calls actually ran,
     * reasoning/thinking tokens, and why the model stopped generating. Called in addition to
     * saveTokenUsage(), which keeps aggregating the same numbers per day for budget checks and
     * the admin overview.
     */
    public function logRequestDetail(
        DateTimeImmutable $now,
        PluginIdentity $plugin_identity,
        string $model,
        int $user_id,
        int $input_tokens,
        int $output_tokens,
        int $thinking_tokens,
        int $tool_tokens,
        int $total_tokens,
        int $rounds,
        int $tool_calls,
        string $finish_reason,
        string $usage_type = 'LLM',
        int $image_count = 0,
    ): void {
        (new arTokenUsageLog())
            ->setTs($now->format('Y-m-d H:i:s'))
            ->setPlugin($plugin_identity->name)
            ->setModel($model)
            ->setUsageType($usage_type)
            ->setUserId($user_id)
            ->setInputTokens($input_tokens)
            ->setOutputTokens($output_tokens)
            ->setThinkingTokens($thinking_tokens)
            ->setToolTokens($tool_tokens)
            ->setTotalTokens($total_tokens)
            ->setRounds($rounds)
            ->setToolCalls($tool_calls)
            ->setFinishReason(mb_substr($finish_reason, 0, 32))
            ->setImageCount($image_count)
            ->create();
    }

    /**
     * Pictures one user generated in the calendar month $now falls into - the sum the per-user
     * picture limit is checked against, and the one the profile page and the usage statistics
     * show. One query for all three, so that a figure shown and a refusal cannot disagree.
     *
     * @throws \DateMalformedStringException
     */
    public function userImagesThisMonth(DateTimeImmutable $now, int $user_id): int
    {
        $month_start = self::monthStart($now);

        return $this->sumImages($month_start, $month_start->modify('+1 month'), $user_id);
    }

    /**
     * Pictures the whole installation generated in the calendar month $now falls into.
     *
     * @throws \DateMalformedStringException
     */
    public function globalImagesThisMonth(DateTimeImmutable $now): int
    {
        $month_start = self::monthStart($now);

        return $this->sumImages($month_start, $month_start->modify('+1 month'), null);
    }

    private function sumImages(DateTimeImmutable $from, DateTimeImmutable $until, ?int $user_id): int
    {
        global $DIC;
        $db = $DIC->database();

        $table_name = arTokenUsage::TABLE_NAME;
        $types = ['text', 'date', 'date'];
        $values = [self::USAGE_TYPE_IMAGE, $from->format('Y-m-d'), $until->format('Y-m-d')];
        $user_condition = '';

        if ($user_id !== null) {
            $user_condition = ' AND user_id = %s';
            $types[] = 'integer';
            $values[] = $user_id;
        }

        $res = $db->queryF(
            "SELECT COALESCE(SUM(image_count), 0) AS used_images
                FROM {$table_name}
                WHERE usage_type = %s
                    AND date >= %s
                    AND date < %s{$user_condition}",
            $types,
            $values,
        );

        $row = $db->fetchAssoc($res);

        return (int) ($row['used_images'] ?? 0);
    }

    private function estimateTokensFromText(string $text): int
    {
        $len = mb_strlen($text, 'UTF-8');
        return (int) ceil($len / 4); // grob: 4 Zeichen ~ 1 Token
    }

    /**
     * @param list<array{role:string, content:string}> $messages
     */
    private function estimateTokensFromMessages(array $messages): int
    {
        $tokens = 0;

        foreach ($messages as $m) {
            $tokens += $this->estimateTokensFromText(($m['role'] ?? '') . ': ' . ($m['content'] ?? ''));
            $tokens += 6; // grober Overhead pro Message (Formatierung/Metadata)
        }

        return $tokens;
    }

    /**
     * Conservative estimation for embedding tokens of a single text chunk.
     *
     * The calculation is intentionally safe:
     * - 1 token per 3 UTF-8 characters
     * - plus a small fixed overhead per chunk
     * - rounded up
     *
     */
    public function estimateEmbeddingTokensForText(
        string $text,
        int $fixed_overhead_tokens = 8,
    ): int {
        $text = trim($text);

        if ($text === '') {
            return $fixed_overhead_tokens;
        }

        $char_count = mb_strlen($text, 'UTF-8');

        // Conservative estimate: 1 token per 3 characters.
        $estimated_tokens = (int) ceil($char_count / 3);

        return $estimated_tokens + max(0, $fixed_overhead_tokens);
    }

    /**
     * Estimates embedding tokens for a list of text chunks/documents.
     *
     * @param array<int, string> $chunks
     */
    public function estimateEmbeddingTokensForChunks(
        array $chunks,
        int $fixed_overhead_tokens_per_chunk = 8,
    ): int {
        $total_tokens = 0;

        foreach ($chunks as $chunk) {
            $total_tokens += $this->estimateEmbeddingTokensForText(
                (string) $chunk,
                $fixed_overhead_tokens_per_chunk,
            );
        }

        return $total_tokens;
    }
}
