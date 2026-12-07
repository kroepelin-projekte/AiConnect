<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;

/**
 * Dates written the way a reader writes them, in the language and the time zone of the person
 * asking.
 *
 * The built-in tools hand their answers to a language model as plain text, and a model repeats
 * what it is given. "2026-09-17T14:35:12+02:00" comes back out of it as a machine timestamp, which
 * is the one thing an answer to "when is my next appointment?" must not be - so every moment these
 * tools mention goes through here first.
 *
 * `IntlDateFormatter` does the wording, because the month and weekday names of every language ILIAS
 * speaks are already in ICU and repeating them in the plugin's language files would mean keeping a
 * second, worse copy. The fallback below is for the installation that does not have ext-intl, and
 * for a locale ICU does not know: it prints numbers and English names rather than nothing.
 *
 * `class_exists(IntlDateFormatter::class)` is **not** the test for "is intl there". ILIAS ships
 * `symfony/polyfill-intl-icu`, which declares the class on a server without the extension - and
 * whose constructor throws for every locale but "en". On such a server a German user got no
 * calendar at all, because the tool's catch-all turned that exception into "could not be read".
 */
final class ReadableDate
{
    public function __construct(
        private readonly string $locale,
        private readonly DateTimeZone $zone,
    ) {}

    /**
     * The formatter for the user of the current request: their interface language and, unless a
     * caller insists on another one, their own time zone.
     */
    public static function forCurrentUser(?DateTimeZone $zone = null): self
    {
        global $DIC;

        $locale = 'en';
        $user_zone = null;

        try {
            $locale = $DIC->user()->getLanguage() ?: 'en';
            $user_zone = new DateTimeZone($DIC->user()->getTimeZone());
        } catch (\Throwable) {
            // A user without a language or with a time zone preference ILIAS accepted but PHP does
            // not know is not a reason to answer nothing: English and the server's zone are wrong
            // in the small rather than in the large.
        }

        return new self($locale, $zone ?? $user_zone ?? new DateTimeZone(date_default_timezone_get()));
    }

    public function zone(): DateTimeZone
    {
        return $this->zone;
    }

    /**
     * "Donnerstag, 17. September 2026 um 14:35"
     */
    public function dateTime(DateTimeInterface $moment): string
    {
        return $this->format($moment, IntlDateFormatter::FULL, IntlDateFormatter::SHORT, 'l, j. F Y, H:i');
    }

    /**
     * "Donnerstag, 17. September 2026"
     */
    public function date(DateTimeInterface $moment): string
    {
        return $this->format($moment, IntlDateFormatter::FULL, IntlDateFormatter::NONE, 'l, j. F Y');
    }

    /**
     * "17.09.2026, 14:35" - short enough to put several on one line.
     */
    public function shortDateTime(DateTimeInterface $moment): string
    {
        return $this->format($moment, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'd.m.Y, H:i');
    }

    /**
     * "17.09.2026"
     */
    public function shortDate(DateTimeInterface $moment): string
    {
        return $this->format($moment, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, 'd.m.Y');
    }

    /**
     * "14:35"
     */
    public function time(DateTimeInterface $moment): string
    {
        return $this->format($moment, IntlDateFormatter::NONE, IntlDateFormatter::SHORT, 'H:i');
    }

    private function format(
        DateTimeInterface $moment,
        int $date_type,
        int $time_type,
        string $fallback_pattern,
    ): string {
        if (extension_loaded('intl')) {
            try {
                $formatter = IntlDateFormatter::create($this->locale, $date_type, $time_type, $this->zone);

                if ($formatter instanceof IntlDateFormatter) {
                    $formatted = $formatter->format($moment);

                    if (is_string($formatted) && $formatted !== '') {
                        return $formatted;
                    }
                }
            } catch (\Throwable) {
                // Fall through to the plain format: a date in the wrong language is still a date.
            }
        }

        return \DateTimeImmutable::createFromInterface($moment)
            ->setTimezone($this->zone)
            ->format($fallback_pattern);
    }
}
