<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use AiConnect\ImageGeneration\ImageBudgetStatus;
use AiConnect\ImageGeneration\ImageGenerator;
use DateTimeImmutable;
use ilAiConnectPlugin;
use ilDate;
use ilDatePresentation;
use ILIAS\DI\Container;
use ILIAS\UI\Component\Component;
use ILIAS\UI\Component\Panel\Panel;
use ilPlugin;

/**
 * The "AI usage" page in a user's own profile: how much of their token budget this week and this
 * month is gone, as the same two bars the model adapter checks before every request.
 *
 * The two bars sit next to each other, the week on the left and the month on the right - the
 * shorter period first, because it is the one that decides whether the next question gets an
 * answer. When no weekly limit is configured there is only the month, across the full width.
 *
 * A third bar counts generated pictures, in pictures, and only for a user who may generate them -
 * everybody else would be shown a limit for something they cannot do.
 *
 * It reads, it never writes, and it shows one user their own figures only - the user of the
 * current request, never an id taken from the request. The administration overview
 * (`ilAiConnectConfigGUI`, tab *Token Verbrauch*) stays the place where somebody else's usage can
 * be looked at, behind the plugin configuration permission.
 */
final class ProfileUsagePage
{
    public function __construct(
        private readonly Container $dic,
        private readonly ilAiConnectPlugin|ilPlugin $plugin,
    ) {}

    /**
     * @throws \DateMalformedStringException
     */
    public function render(): string
    {
        $status = (new TokenUsageHandler())->budgetStatusFor(
            date_create_immutable(),
            $this->dic->user()->getId(),
            new BudgetConfig(ilAiConnectPlugin::getSettings()),
        );

        $components = [];

        $exhausted_message = $this->exhaustedMessage($status);
        if ($exhausted_message !== null) {
            $components[] = $exhausted_message;
        }

        // A labelled divider rather than an enclosing panel: the two halves are panels themselves,
        // and a panel inside a panel buys a second frame around every bar for nothing.
        $components[] = $this->dic->ui()->factory()->divider()->horizontal()->withLabel(
            $this->plugin->txt('profile_usage_title'),
        );

        $components[] = $this->bars($status, $this->imageStatus());

        $components[] = $this->dic->ui()->factory()->legacy()->content(
            '<p class="small">' . $this->nlToBr($this->plugin->txt('profile_usage_byline')) . '</p>',
        );

        return $this->dic->ui()->renderer()->render($components);
    }

    /**
     * One panel, or two side by side.
     *
     * An Evenly Distributed Horizontal Alignment gives both halves the same width and puts them
     * under each other when the screen gets narrow, which is what a phone needs and what a manual
     * two-column layout would not do. A single panel is returned on its own rather than as an
     * alignment of one, so the month keeps the full width when no weekly limit applies.
     *
     * @throws \DateMalformedStringException
     */
    private function bars(BudgetStatus $status, ?ImageBudgetStatus $images): Component
    {
        $panels = array_values(array_filter([
            $this->weekPanel($status),
            $this->monthPanel($status),
            $images !== null ? $this->imagePanel($images) : null,
        ]));

        if (count($panels) === 1) {
            return $panels[0];
        }

        return $this->dic->ui()->factory()->layout()->alignment()->horizontal()->evenlyDistributed(...$panels);
    }

    /**
     * The picture figures, or null when this user may not generate any. Read through the generator,
     * so that the bar comes from the same query `generate()` refuses on.
     */
    private function imageStatus(): ?ImageBudgetStatus
    {
        $generator = new ImageGenerator(ilAiConnectPlugin::getSettings(), $this->dic);

        return $generator->isAllowed() ? $generator->status() : null;
    }

    /**
     * @throws \DateMalformedStringException
     */
    private function imagePanel(ImageBudgetStatus $images): Panel
    {
        return $this->panel(
            $this->plugin->txt('profile_usage_images_title'),
            $this->period($images->month_start, $images->month_start->modify('+1 month -1 day')),
            $images->monthly_used,
            $images->monthly_limit,
            $images->remaining(),
            fn(int $value): string => $this->images($value),
        );
    }

    /**
     * @throws \DateMalformedStringException
     */
    private function monthPanel(BudgetStatus $status): Panel
    {
        return $this->panel(
            $this->plugin->txt('profile_usage_month_title'),
            $this->period($status->month_start, $status->month_start->modify('+1 month -1 day')),
            $status->monthly_used,
            $status->monthly_limit,
            $status->monthlyRemaining(),
        );
    }

    /**
     * Null when no weekly limit is configured: an empty bar labelled "week" would suggest a limit
     * that does not exist.
     *
     * @throws \DateMalformedStringException
     */
    private function weekPanel(BudgetStatus $status): ?Panel
    {
        if ($status->weekly_limit === null) {
            return null;
        }

        return $this->panel(
            $this->plugin->txt('profile_usage_week_title'),
            $this->period($status->week_start, $status->week_start->modify('+6 days')),
            $status->weekly_used,
            $status->weekly_limit,
            (int) $status->weeklyRemaining(),
        );
    }

    /**
     * @param (\Closure(int): string)|null $format how a figure is written; tokens unless given
     */
    private function panel(
        string $title,
        string $period,
        int $used,
        int $limit,
        int $remaining,
        ?\Closure $format = null,
    ): Panel {
        $format ??= fn(int $value): string => $this->tokens($value);

        return $this->dic->ui()->factory()->panel()->standard($title, [
            $this->meter($used, $limit),
            $this->dic->ui()->factory()->listing()->descriptive([
                $this->plugin->txt('profile_usage_period') => $period,
                $this->plugin->txt('profile_usage_used') => $format($used),
                $this->plugin->txt('profile_usage_limit') => $format($limit),
                $this->plugin->txt('profile_usage_remaining') => $format($remaining),
            ]),
        ]);
    }

    /**
     * The bar itself. The maximum is floored at 1 because a Progress Meter divides by it, and a
     * budget of 0 - which means "no requests at all" - would otherwise take the profile page down
     * with a division by zero rather than showing a full bar.
     *
     * `ProgressMeterBox` keeps it to a readable width; left to itself it fills half the screen.
     */
    private function meter(int $used, int $limit): Component
    {
        $meter = $this->dic->ui()->factory()->chart()->progressMeter()->standard(
            max(1, $limit),
            min($used, max(1, $limit)),
        )->withMainText($this->plugin->txt('profile_usage_used'));

        return ProgressMeterBox::constrain($this->dic, $meter);
    }

    private function exhaustedMessage(BudgetStatus $status): ?Component
    {
        if ($status->monthlyRemaining() <= 0) {
            return $this->dic->ui()->factory()->messageBox()->info(
                $this->plugin->txt('profile_usage_exhausted_month'),
            );
        }

        if ($status->weeklyRemaining() !== null && $status->weeklyRemaining() <= 0) {
            return $this->dic->ui()->factory()->messageBox()->info(
                $this->plugin->txt('profile_usage_exhausted_week'),
            );
        }

        return null;
    }

    /**
     * A start and an end day in the reader's own date format.
     *
     * Relative dates are switched off for the call: ilDatePresentation would otherwise render
     * today's date as "today", and "Zeitraum: today - 30.09.2026" reads like a bug. The previous
     * setting is restored, because the flag is global and the profile page is rendered inside a
     * request that may format dates of its own afterwards.
     */
    private function period(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $relative_dates = ilDatePresentation::useRelativeDates();
        ilDatePresentation::setUseRelativeDates(false);

        try {
            return ilDatePresentation::formatPeriod(
                new ilDate($from->format('Y-m-d'), IL_CAL_DATE),
                new ilDate($to->format('Y-m-d'), IL_CAL_DATE),
            );
        } finally {
            ilDatePresentation::setUseRelativeDates($relative_dates);
        }
    }

    private function tokens(int $value): string
    {
        $german = str_starts_with($this->dic->language()->getLangKey(), 'de');

        return number_format($value, 0, ',', $german ? '.' : ',')
            . ' ' . $this->plugin->txt('profile_usage_tokens');
    }

    private function images(int $value): string
    {
        $german = str_starts_with($this->dic->language()->getLangKey(), 'de');

        return number_format($value, 0, ',', $german ? '.' : ',')
            . ' ' . $this->plugin->txt('profile_usage_images');
    }

    private function nlToBr(string $text): string
    {
        // The language file stores line breaks as a literal backslash-n, exactly as the
        // configuration form's byline does; stripcslashes turns them into real newlines. Escaped
        // before nl2br, because the result goes into the page as raw HTML.
        return nl2br(htmlspecialchars(stripcslashes($text), ENT_QUOTES, 'UTF-8'), false);
    }
}
