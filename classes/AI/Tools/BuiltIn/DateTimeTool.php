<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use DateTimeImmutable;
use DateTimeZone;
use ilAiConnectPlugin;
use Throwable;

/**
 * What day and what time it is, for the person asking.
 *
 * A language model has no clock. Without this it answers "what is today's date?" from whatever was
 * in its training data, and - worse, because it looks right - it answers "which of my appointments
 * are still to come?" by comparing dates against a year that has already passed. Every other
 * built-in tool that returns a date therefore has this one behind it, and the model is told to ask
 * here before it reasons about "today", "next week" or "overdue".
 *
 * The time zone is the user's own (ILIAS falls back to the installation's calendar default), not
 * the server's and not UTC: a lesson at 09:00 is at 09:00 for the person who has to be there.
 */
final class DateTimeTool
{
    /**
     * The current date and time.
     *
     * @param string $timezone An IANA time zone name such as "Europe/Berlin". Leave it empty to get the time in the user's own time zone.
     */
    public function __invoke(string $timezone = ''): string
    {
        try {
            $zone = $this->resolveZone($timezone);
            $readable = ReadableDate::forCurrentUser($zone);
            $now = new DateTimeImmutable('now', $zone);

            $lines = [
                'Now: ' . $readable->dateTime($now),
                'Time zone: ' . $zone->getName() . ' (UTC' . $now->format('P') . ')',
                'ISO 8601: ' . $now->format('c'),
                // The model is given the pieces it would otherwise have to derive - and derives
                // wrongly often enough to matter. "Which week are we in?" and "is that still this
                // month?" are both questions it can now read off instead of computing.
                'ISO week: ' . $now->format('o-\WW') . ', weekday ' . $now->format('N') . ' of 7',
                'Day of year: ' . ((int) $now->format('z') + 1) . ' of ' . ($now->format('L') === '1' ? 366 : 365),
            ];

            return implode("\n", $lines);
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect date/time tool failed: ' . $e->getMessage());

            return 'The current date and time could not be determined.';
        }
    }

    /**
     * The zone asked for, if PHP knows it, and the user's own otherwise.
     *
     * An unknown name is answered with the user's zone rather than with an error on purpose: the
     * model tends to pass city names and abbreviations ("Berlin", "CET"), and a correct answer in
     * the wrong-but-plausible zone is worth more to the reader than a refusal. The zone is named in
     * the output either way, so a mistake is visible.
     */
    private function resolveZone(string $timezone): DateTimeZone
    {
        $timezone = trim($timezone);

        if ($timezone !== '') {
            try {
                return new DateTimeZone($timezone);
            } catch (Throwable) {
                // fall through to the user's zone
            }
        }

        return ReadableDate::forCurrentUser()->zone();
    }
}
