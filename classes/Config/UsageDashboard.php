<?php

declare(strict_types=1);

namespace AiConnect\Config;

use AiConnect\ImageGeneration\ImageGenerationConfig;
use AiConnect\Usage\BudgetConfig;
use AiConnect\Usage\BudgetPressure;
use AiConnect\Usage\PeriodUsage;
use AiConnect\Usage\ProgressMeterBox;
use AiConnect\Usage\RequestSignals;
use AiConnect\Usage\TokenUsageHandler;
use AiConnect\Usage\UsageStatistics;
use DateTimeImmutable;
use ilAiConnectPlugin;
use ilCalendarUtil;
use ILIAS\Data\Factory as DataFactory;
use ILIAS\DI\Container;
use ILIAS\UI\Component\Component;
use ilPlugin;

/**
 * The block of key figures above the two usage tables in the *Token Verbrauch* tab.
 *
 * The tables answer "what was spent". They cannot answer the three questions an administrator
 * actually arrives with, because each of them needs a comparison the tables do not draw:
 *
 * 1. **Is this month unusual?** - the month against the one before it, with the LLM half and the
 *    embedding half kept apart, because one indexing run outweighs a month of conversations and
 *    the two are charged to different people.
 * 2. **Is anybody being refused?** - the count of users whose budget is used up. Nothing else in
 *    ILIAS says this: a refused user sees a message, and unless they open their own profile page,
 *    nobody else ever learns of it.
 * 3. **Where is it going, and is it going there for a good reason?** - the split per plugin and
 *    per model, and the four signals from the per-request log that explain a surprising bill:
 *    answers cut off, tool-calling loops that run several rounds, tools nobody calls.
 *
 * It draws only. Every number comes from `AiConnect\Usage\UsageStatistics`, so that the same
 * figures can be printed from `tests/Manual/usage_stats.php` without a browser.
 */
final class UsageDashboard
{
    /** How far back the history chart looks. Twelve months make a year comparable at a glance. */
    private const int HISTORY_MONTHS = 12;

    /** The window for the per-request signals: long enough to smooth a quiet week, short enough to still be news. */
    private const int SIGNAL_DAYS = 30;

    /** How many plugins/models a distribution chart shows before the tail is summed up. */
    private const int DISTRIBUTION_ROWS = 8;

    /**
     * The two series colours, taken from the accessible categorical palette ILIAS uses in its own
     * chart examples. LLM is the dark one because it is the figure that is read first.
     */
    private const string COLOR_LLM = '#12436D';
    private const string COLOR_EMBEDDING = '#28A197';

    private readonly UsageStatistics $statistics;
    private readonly DataFactory $data;

    public function __construct(
        private readonly Container $dic,
        private readonly ilAiConnectPlugin|ilPlugin $plugin,
    ) {
        $this->statistics = new UsageStatistics($dic->database());
        $this->data = new DataFactory();
    }

    /**
     * @return list<Component>
     * @throws \DateMalformedStringException
     */
    public function components(): array
    {
        $now = date_create_immutable();

        $month_start = TokenUsageHandler::monthStart($now);
        $previous_start = $month_start->modify('-1 month');

        $current = $this->statistics->period($month_start, $month_start->modify('+1 month'));
        $previous = $this->statistics->period($previous_start, $month_start);
        $history = $this->statistics->monthlyHistory($now, self::HISTORY_MONTHS);

        $anything_at_all = !$current->isEmpty()
            || array_sum(array_map(static fn(array $m): int => $m['llm'] + $m['embedding'], $history)) > 0;

        if (!$anything_at_all) {
            return [$this->dic->ui()->factory()->messageBox()->info($this->plugin->txt('stats_no_data'))];
        }

        $components = [
            $this->dic->ui()->factory()->divider()->horizontal()->withLabel(
                $this->plugin->txt('stats_title'),
            ),
            $this->monthPanel($current, $previous, $month_start, $previous_start),
            $this->budgetPanel($now, $current),
        ];

        $images = $this->imagePanel($now, $current, $previous, $previous_start);
        if ($images !== null) {
            $components[] = $images;
        }

        $chart = $this->historyChart($history);
        if ($chart !== null) {
            $components[] = $chart;
        }

        $components[] = $this->distributionCharts($month_start, $month_start->modify('+1 month'));
        $components[] = $this->signalsPanel($now);

        return $components;
    }

    /**
     * The month against the one before it.
     *
     * Every total carries its change, and a change is only shown when the earlier month had
     * something to compare against - "+∞ %" against a month with no usage is not a statement about
     * this month.
     */
    private function monthPanel(
        PeriodUsage $current,
        PeriodUsage $previous,
        DateTimeImmutable $month_start,
        DateTimeImmutable $previous_start,
    ): Component {
        $previous_name = $this->monthName($previous_start);

        $items = [
            $this->plugin->txt('table_total_tokens') => $this->withChange(
                $current->total(),
                $previous->total(),
                $previous_name,
            ),
            $this->plugin->txt('stats_llm') => $this->withChange(
                $current->llm_total,
                $previous->llm_total,
                $previous_name,
            ),
            $this->plugin->txt('stats_embedding') => $this->withChange(
                $current->embedding_total,
                $previous->embedding_total,
                $previous_name,
            ),
            $this->plugin->txt('stats_llm_requests') => $this->number($current->llm_requests),
            $this->plugin->txt('stats_active_users') => $this->number($current->llm_users),
            $this->plugin->txt('stats_per_user') => $this->number($current->tokensPerUser()),
            $this->plugin->txt('stats_per_request') => $this->number($current->tokensPerRequest()),
        ];

        return $this->dic->ui()->factory()->panel()->standard(
            sprintf($this->plugin->txt('stats_month_title'), $this->monthName($month_start)),
            [$this->dic->ui()->factory()->listing()->characteristicValue()->text($items)],
        );
    }

    /**
     * Who is being refused, and who is about to be.
     *
     * @throws \DateMalformedStringException
     */
    private function budgetPanel(DateTimeImmutable $now, PeriodUsage $current): Component
    {
        $config = new BudgetConfig(ilAiConnectPlugin::getSettings());
        $pressure = $this->statistics->budgetPressure($config, $now);

        $items = [
            $this->plugin->txt('stats_budget_monthly') => $this->tokens($pressure->monthly_limit),
            $this->plugin->txt('stats_budget_at_limit') => sprintf(
                $this->plugin->txt('stats_budget_of_active'),
                $this->number($pressure->at_monthly),
                $this->number($pressure->active_users),
            ),
            sprintf($this->plugin->txt('stats_budget_near_limit'), BudgetPressure::WARNING_PERCENT)
                => $this->number($pressure->near_monthly),
            $this->plugin->txt('stats_budget_weekly') => $pressure->weekly_limit === null
                ? $this->plugin->txt('stats_budget_weekly_off')
                : sprintf(
                    $this->plugin->txt('stats_budget_weekly_value'),
                    $this->number($pressure->weekly_limit),
                    $config->weeklyBudgetPercent(),
                ),
        ];

        if ($pressure->weekly_limit !== null) {
            $items[$this->plugin->txt('stats_budget_at_weekly_limit')] = $this->number($pressure->at_weekly);
        }

        $contents = [];

        if ($pressure->anybodyBlocked()) {
            $contents[] = $this->dic->ui()->factory()->messageBox()->info(
                $this->plugin->txt('stats_budget_blocked'),
            );
        }

        $contents[] = $this->dic->ui()->factory()->listing()->characteristicValue()->text($items);

        $global = $this->globalLimitMeter($current);
        if ($global !== null) {
            $contents[] = $global;
        }

        return $this->dic->ui()->factory()->panel()->standard(
            $this->plugin->txt('stats_budget_title'),
            $contents,
        );
    }

    /**
     * Generated pictures this month, in pictures: how many, by how many people, how many of those
     * are at their limit, and the installation's limit as a bar when one is set.
     *
     * Shown while the feature is switched on, and also while it is off but pictures were generated
     * this month - switching it off must not hide what it already cost. Null otherwise, so that an
     * installation which never uses it is not shown a panel of zeros.
     *
     * @throws \DateMalformedStringException
     */
    private function imagePanel(
        DateTimeImmutable $now,
        PeriodUsage $current,
        PeriodUsage $previous,
        DateTimeImmutable $previous_start,
    ): ?Component {
        $config = new ImageGenerationConfig(ilAiConnectPlugin::getSettings());

        if (!$config->isActive() && $current->image_count === 0) {
            return null;
        }

        $f = $this->dic->ui()->factory();
        $pressure = $this->statistics->imagePressure($config->monthlyLimit(), $now);

        $items = [
            $this->plugin->txt('stats_images') => $this->withChange(
                $current->image_count,
                $previous->image_count,
                $this->monthName($previous_start),
            ),
            $this->plugin->txt('stats_image_requests') => $this->number($current->image_requests),
            $this->plugin->txt('stats_image_users') => $this->number($current->image_users),
            $this->plugin->txt('stats_image_limit') => $this->images($config->monthlyLimit()),
            $this->plugin->txt('stats_image_at_limit') => sprintf(
                $this->plugin->txt('stats_budget_of_active'),
                $this->number($pressure['at_limit']),
                $this->number($pressure['users']),
            ),
        ];

        if ($current->image_tokens > 0) {
            $items[$this->plugin->txt('stats_image_tokens')] = $this->tokens($current->image_tokens);
        }

        $contents = [$f->listing()->characteristicValue()->text($items)];

        $global_limit = $config->globalLimit();
        if ($global_limit !== null && $global_limit > 0) {
            $contents[] = $f->panel()->sub(
                $this->plugin->txt('stats_image_global_limit'),
                [
                    ProgressMeterBox::constrain(
                        $this->dic,
                        $f->chart()->progressMeter()->standard($global_limit, min($current->image_count, $global_limit))
                            ->withMainText($this->plugin->txt('profile_usage_used')),
                    ),
                    $f->listing()->characteristicValue()->text([
                        $this->plugin->txt('profile_usage_used') => $this->images($current->image_count),
                        $this->plugin->txt('profile_usage_limit') => $this->images($global_limit),
                        $this->plugin->txt('profile_usage_remaining') => $this->images(max(0, $global_limit - $current->image_count)),
                    ]),
                ],
            );
        }

        return $f->panel()->standard($this->plugin->txt('stats_image_title'), $contents);
    }

    /**
     * The installation-wide monthly limit as a bar, when one is configured.
     *
     * It is drawn from the month's LLM total because that is the sum
     * `TokenUsageHandler::isGlobalMonthlyTokenLimitReached()` compares - the limit that stops the
     * whole installation, not the per-user one.
     */
    private function globalLimitMeter(PeriodUsage $current): ?Component
    {
        $settings = ilAiConnectPlugin::getSettings();

        if ($settings->get('global_monthly_token_limit_active', '0') !== '1') {
            return null;
        }

        $limit = (int) $settings->get('global_monthly_token_limit', '0');

        if ($limit <= 0) {
            return null;
        }

        $f = $this->dic->ui()->factory();

        return $f->panel()->sub(
            $this->plugin->txt('stats_global_limit'),
            [
                ProgressMeterBox::constrain(
                    $this->dic,
                    $f->chart()->progressMeter()->standard($limit, min($current->llm_total, $limit))
                        ->withMainText($this->plugin->txt('profile_usage_used')),
                ),
                $f->listing()->characteristicValue()->text([
                    $this->plugin->txt('profile_usage_used') => $this->tokens($current->llm_total),
                    $this->plugin->txt('profile_usage_limit') => $this->tokens($limit),
                    $this->plugin->txt('profile_usage_remaining') => $this->tokens(max(0, $limit - $current->llm_total)),
                ]),
            ],
        );
    }

    /**
     * Twelve months, LLM and embedding side by side.
     *
     * @param list<array{year:int, month:int, llm:int, embedding:int}> $history
     */
    private function historyChart(array $history): ?Component
    {
        $llm_label = $this->plugin->txt('stats_llm');
        $embedding_label = $this->plugin->txt('stats_embedding');

        $dimension = $this->data->dimension()->cardinal();
        $dataset = $this->data->dataset([
            $llm_label => $dimension,
            $embedding_label => $dimension,
        ]);

        foreach ($history as $month) {
            $label = ilCalendarUtil::_numericMonthToString($month['month'], false)
                . ' ' . substr((string) $month['year'], -2);

            $dataset = $dataset->withPoint($label, [
                $llm_label => $month['llm'],
                $embedding_label => $month['embedding'],
            ]);
        }

        return $this->chartPanel(
            $this->plugin->txt('stats_history_title'),
            $this->dic->ui()->factory()->chart()->bar()->vertical(
                $this->plugin->txt('stats_history_title'),
                $dataset,
                $this->barConfigs($llm_label, $embedding_label),
            )->withTitleVisible(false),
        );
    }

    /**
     * Per plugin and per model, for the running month, next to each other.
     *
     * @throws \DateMalformedStringException
     */
    private function distributionCharts(DateTimeImmutable $from, DateTimeImmutable $until): Component
    {
        $by_plugin = $this->distributionChart(
            $this->plugin->txt('stats_by_plugin_title'),
            $this->statistics->distribution(UsageStatistics::BY_PLUGIN, $from, $until),
        );

        $by_model = $this->distributionChart(
            $this->plugin->txt('stats_by_model_title'),
            $this->statistics->distribution(UsageStatistics::BY_MODEL, $from, $until),
        );

        return $this->dic->ui()->factory()->layout()->alignment()->horizontal()->evenlyDistributed(
            $by_plugin,
            $by_model,
        );
    }

    /**
     * One horizontal chart. Everything past the first few rows is summed into one "others" bar
     * rather than dropped, so the bars still add up to the month's total.
     *
     * @param list<array{name:string, llm:int, embedding:int, total:int}> $rows
     */
    private function distributionChart(string $title, array $rows): Component
    {
        $llm_label = $this->plugin->txt('stats_llm');
        $embedding_label = $this->plugin->txt('stats_embedding');

        if ($rows === []) {
            return $this->dic->ui()->factory()->panel()->standard(
                $title,
                [$this->dic->ui()->factory()->messageBox()->info($this->plugin->txt('stats_no_data_month'))],
            );
        }

        $shown = array_slice($rows, 0, self::DISTRIBUTION_ROWS);
        $rest = array_slice($rows, self::DISTRIBUTION_ROWS);

        if ($rest !== []) {
            $shown[] = [
                'name' => sprintf($this->plugin->txt('stats_others'), count($rest)),
                'llm' => array_sum(array_column($rest, 'llm')),
                'embedding' => array_sum(array_column($rest, 'embedding')),
                'total' => array_sum(array_column($rest, 'total')),
            ];
        }

        $dimension = $this->data->dimension()->cardinal();
        $dataset = $this->data->dataset([
            $llm_label => $dimension,
            $embedding_label => $dimension,
        ]);

        foreach ($shown as $row) {
            $dataset = $dataset->withPoint($row['name'], [
                $llm_label => $row['llm'],
                $embedding_label => $row['embedding'],
            ]);
        }

        return $this->chartPanel(
            $title,
            $this->dic->ui()->factory()->chart()->bar()->horizontal(
                $title,
                $dataset,
                $this->barConfigs($llm_label, $embedding_label),
            )->withTitleVisible(false),
        );
    }

    /**
     * What the per-request log says about the last 30 days.
     */
    private function signalsPanel(DateTimeImmutable $now): Component
    {
        $f = $this->dic->ui()->factory();
        $title = sprintf($this->plugin->txt('stats_signals_title'), self::SIGNAL_DAYS);

        $signals = $this->statistics->requestSignals($now, self::SIGNAL_DAYS);

        if ($signals === null || $signals->isEmpty()) {
            return $f->panel()->standard(
                $title,
                [$f->messageBox()->info($this->plugin->txt('stats_signals_none'))],
            );
        }

        $items = [
            $this->plugin->txt('stats_signals_requests') => $this->number($signals->requests),
            $this->plugin->txt('stats_signals_truncated') => sprintf(
                $this->plugin->txt('stats_signals_of_requests'),
                $this->number($signals->truncated),
                $this->percent($signals->truncatedPercent()),
            ),
            $this->plugin->txt('stats_signals_rounds') => number_format(
                $signals->roundsPerRequest(),
                1,
                ',',
                '.',
            ),
            $this->plugin->txt('stats_signals_tool_calls') => sprintf(
                $this->plugin->txt('stats_signals_of_requests'),
                $this->number($signals->with_tool_calls),
                $this->percent($signals->toolCallPercent()),
            ),
            $this->plugin->txt('stats_signals_thinking') => $signals->thinkingPercent() === null
                ? $this->plugin->txt('stats_signals_thinking_none')
                : $this->percent($signals->thinkingPercent()),
        ];

        return $f->panel()->standard($title, [
            $f->listing()->characteristicValue()->text($items),
            $f->legacy()->content(
                '<p class="small">' . htmlspecialchars(
                    $this->plugin->txt('stats_signals_byline'),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8',
                ) . '</p>',
            ),
        ]);
    }

    /**
     * @return array<string, \ILIAS\UI\Component\Chart\Bar\BarConfig>
     */
    private function barConfigs(string $llm_label, string $embedding_label): array
    {
        $llm = (new \ILIAS\UI\Component\Chart\Bar\BarConfig())
            ->withColor($this->data->color(self::COLOR_LLM));
        $embedding = (new \ILIAS\UI\Component\Chart\Bar\BarConfig())
            ->withColor($this->data->color(self::COLOR_EMBEDDING));

        return [$llm_label => $llm, $embedding_label => $embedding];
    }

    /**
     * A chart inside a panel, so that it carries the same frame and heading as everything else on
     * the tab. The chart's own title is switched off rather than left to render a second heading.
     */
    private function chartPanel(string $title, Component $chart): Component
    {
        return $this->dic->ui()->factory()->panel()->standard($title, [$chart]);
    }

    private function withChange(int $now, int $before, string $previous_name): string
    {
        $change = PeriodUsage::change($now, $before);

        if ($change === null) {
            return $this->number($now);
        }

        return sprintf(
            '%s (%s%s %% %s)',
            $this->number($now),
            $change >= 0 ? '+' : '−',
            number_format(abs($change), $change !== 0.0 && abs($change) < 10 ? 1 : 0, ',', '.'),
            sprintf($this->plugin->txt('stats_vs_previous'), $previous_name),
        );
    }

    private function monthName(DateTimeImmutable $month): string
    {
        return ilCalendarUtil::_numericMonthToString((int) $month->format('n'))
            . ' ' . $month->format('Y');
    }

    private function number(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private function tokens(int $value): string
    {
        return sprintf($this->plugin->txt('stats_tokens'), $this->number($value));
    }

    private function images(int $value): string
    {
        return sprintf($this->plugin->txt('stats_images_value'), $this->number($value));
    }

    private function percent(float $value): string
    {
        return number_format($value, $value > 0 && $value < 10 ? 1 : 0, ',', '.') . ' %';
    }
}
