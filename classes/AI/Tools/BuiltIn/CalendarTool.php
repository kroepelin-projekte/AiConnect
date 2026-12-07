<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use DateTimeImmutable;
use DateTimeZone;
use ilAiConnectPlugin;
use ilCalendarCategories;
use ilCalendarCategory;
use ilCalendarEntry;
use ilCalendarSchedule;
use ilCalendarSettings;
use ilCalendarUserSettings;
use ilDate;
use ILIAS\DI\Container;
use ilLink;
use Throwable;

/**
 * The appointments the asking user has in their own ILIAS calendar.
 *
 * This is the calendar as that user sees it: their personal appointments, the calendars of the
 * courses and groups they belong to, the sessions and exercise deadlines those calendars pull in,
 * and consultation hours they have booked. Which of those are visible is not decided here - it is
 * decided by `ilCalendarCategories`, the same class the calendar page itself goes through, so a
 * calendar the user has hidden stays hidden and a course they left is gone.
 *
 * Appointments are not in the vector index and never will be: they change by the hour, they are
 * per-person, and an embedding of "Teambesprechung" is worth nothing anyway. Answering "when is my
 * next appointment?" needs the calendar, at the moment of the question.
 *
 * Recurring appointments are the reason this goes through `ilCalendarSchedule` rather than the
 * `cal_entries` table. A weekly series is *one* row with a recurrence rule; the occurrences only
 * exist once somebody calculates them for a period, which is what the schedule does - together with
 * the exclusions, the exercise and session filters and the bookings that would otherwise all have
 * to be reimplemented here, wrongly.
 */
final class CalendarTool
{
    private const int DEFAULT_DAYS_AHEAD = 14;
    private const int MAX_DAYS = 366;

    /** Calculated occurrences are capped well above what is reported, so the cut is ours, not the schedule's. */
    private const int MAX_EVENTS_CALCULATED = 500;
    private const int MAX_EVENTS_REPORTED = 50;

    private Container $dic;

    public function __construct()
    {
        global $DIC;

        $this->dic = $DIC;
    }

    /**
     * The appointments of the asking user in a period around today.
     *
     * @param int $days_ahead How many days from today to look forward. 14 by default, 366 at most.
     * @param int $days_back How many days before today to include as well. 0 by default, so only what is still to come.
     */
    public function __invoke(int $days_ahead = self::DEFAULT_DAYS_AHEAD, int $days_back = 0): string
    {
        try {
            return $this->collect(
                max(0, min(self::MAX_DAYS, $days_ahead)),
                max(0, min(self::MAX_DAYS, $days_back)),
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect calendar tool failed: ' . $e->getMessage());

            return 'The calendar could not be read.';
        }
    }

    private function collect(int $days_ahead, int $days_back): string
    {
        if (!ilCalendarSettings::_getInstance()->isEnabled()) {
            return 'The calendar is switched off on this installation.';
        }

        $this->initialiseCategories();

        $readable = ReadableDate::forCurrentUser();
        $zone = $readable->zone();
        $today = new DateTimeImmutable('today', $zone);

        $from = $today->modify('-' . $days_back . ' days');
        // One day past the last day that was asked for: the schedule compares against midnight, so
        // without the extra day everything happening *on* the last day would fall outside the
        // window - an "appointments this week" that silently loses Sunday.
        $until = $today->modify('+' . ($days_ahead + 1) . ' days');

        $events = $this->scheduledEvents($from, $until);

        if ($events === []) {
            return 'No appointments between ' . $readable->shortDate($from)
                . ' and ' . $readable->shortDate($until->modify('-1 day')) . '.';
        }

        $lines = [];
        foreach (array_slice($events, 0, self::MAX_EVENTS_REPORTED) as $event) {
            $lines[] = $this->line($event, $readable, $zone);
        }

        if (count($events) > self::MAX_EVENTS_REPORTED) {
            $lines[] = '(' . (count($events) - self::MAX_EVENTS_REPORTED)
                . ' further appointments in this period are not listed; ask for a shorter period)';
        }

        return 'Appointments of the asking user from ' . $readable->shortDate($from)
            . ' to ' . $readable->shortDate($until->modify('-1 day')) . ":\n"
            . implode("\n", $lines);
    }

    /**
     * Make sure the calendar knows which calendars this user has before anything is read from it.
     *
     * `ilCalendarCategories` is a singleton that throws when it is initialised twice, and a chat
     * request can perfectly well arrive on a page that has already done it - the calendar block on
     * the dashboard, for one. So the mode is asked first and initialisation only happens when
     * nobody has done it yet; an already-initialised instance is used as it stands, which is the
     * correct behaviour anyway, because it was initialised for this same user.
     *
     * Which mode is the user's own choice: *membership* pulls in the calendar of every course and
     * group they belong to, *items* only the ones they picked. That is the setting the calendar
     * page reads, and reading it somewhere else would give a chatbot a different calendar from the
     * one the user looks at.
     */
    private function initialiseCategories(): void
    {
        $categories = ilCalendarCategories::_getInstance($this->dic->user()->getId());

        if ($categories->getMode() !== ilCalendarCategories::MODE_UNDEFINED) {
            return;
        }

        $mode = ilCalendarUserSettings::_getInstance()->getCalendarSelectionType()
            === ilCalendarUserSettings::CAL_SELECTION_MEMBERSHIP
                ? ilCalendarCategories::MODE_PERSONAL_DESKTOP_MEMBERSHIP
                : ilCalendarCategories::MODE_PERSONAL_DESKTOP_ITEMS;

        $categories->initialize($mode);
    }

    /**
     * The occurrences in the period, earliest first.
     *
     * `TYPE_HALF_YEAR` rather than `TYPE_PD_UPCOMING`, although "upcoming" is what this usually
     * answers: the upcoming type drops every recurrence that starts before *now*, which would make
     * `days_back` quietly return nothing for series appointments while returning single ones. The
     * period is set explicitly right after, so the type only decides which of the schedule's own
     * filters apply - and half-year applies none of them.
     *
     * @return list<array<string, mixed>>
     */
    private function scheduledEvents(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $start = new ilDate($from->format('Y-m-d'), IL_CAL_DATE);
        $end = new ilDate($until->format('Y-m-d'), IL_CAL_DATE);

        $schedule = new ilCalendarSchedule($start, ilCalendarSchedule::TYPE_HALF_YEAR);
        // Session and exercise calendars hang off a course calendar rather than standing on their
        // own; without this a course's sessions - the appointments people actually ask about - are
        // simply absent.
        $schedule->addSubitemCalendars(true);
        $schedule->setPeriod($start, $end);
        $schedule->setEventsLimit(self::MAX_EVENTS_CALCULATED);
        $schedule->calculate();

        $from_ts = $from->getTimestamp();
        $until_ts = $until->getTimestamp();

        $events = [];
        foreach ($schedule->getScheduledEvents() as $event) {
            $dstart = (int) ($event['dstart'] ?? 0);

            // The schedule widens day-granular periods for the views that need days either side of
            // the seed; the period asked for is the one that gets answered.
            if ($dstart >= $until_ts || (int) ($event['dend'] ?? $dstart) < $from_ts) {
                continue;
            }

            $events[] = $event;
        }

        usort($events, static fn(array $a, array $b): int => $a['dstart'] <=> $b['dstart']);

        return $events;
    }

    private function line(array $event, ReadableDate $readable, DateTimeZone $zone): string
    {
        $entry = $event['event'] ?? null;

        if (!$entry instanceof ilCalendarEntry) {
            return '';
        }

        $parts = ['- ' . $this->period($event, $readable, $zone)];
        $parts[] = '"' . $entry->getPresentationTitle(false) . '"';

        $calendar = $this->calendarName((int) ($event['category_id'] ?? 0));
        if ($calendar !== '') {
            $parts[] = 'calendar: ' . $calendar;
        }

        $location = trim($entry->getLocation());
        if ($location !== '') {
            $parts[] = 'location: ' . $location;
        }

        $description = trim(preg_replace('/\s+/u', ' ', strip_tags($entry->getDescription())) ?? '');
        if ($description !== '') {
            $parts[] = 'description: ' . $this->shorten($description, 300);
        }

        $link = $this->objectLink((int) ($event['category_id'] ?? 0));
        if ($link !== '') {
            $parts[] = 'link: ' . $link;
        }

        return implode(', ', $parts);
    }

    /**
     * When the appointment is, in words.
     *
     * A full-day appointment is stored as a date, not as a moment, and ILIAS keeps those at
     * midnight UTC. Reading it in the user's zone would move a whole-day event in Berlin to the
     * evening before in New York, so full-day appointments are read in UTC and printed without a
     * time - which is what they are.
     */
    private function period(array $event, ReadableDate $readable, DateTimeZone $zone): string
    {
        $fullday = (bool) ($event['fullday'] ?? false);
        $reading_zone = $fullday ? new DateTimeZone('UTC') : $zone;

        $start = (new DateTimeImmutable('@' . (int) $event['dstart']))->setTimezone($reading_zone);
        $end = (new DateTimeImmutable('@' . (int) ($event['dend'] ?? $event['dstart'])))->setTimezone($reading_zone);

        if ($fullday) {
            // A one-day event is stored with start and end on the same day; a multi-day one ends on
            // its last day, so both read correctly as an inclusive range.
            return $start->format('Y-m-d') === $end->format('Y-m-d')
                ? $readable->date($start) . ' (all day)'
                : $readable->date($start) . ' to ' . $readable->date($end) . ' (all day)';
        }

        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $readable->date($start) . ', ' . $readable->time($start) . '-' . $readable->time($end);
        }

        return $readable->shortDateTime($start) . ' to ' . $readable->shortDateTime($end);
    }

    private function calendarName(int $category_id): string
    {
        if ($category_id === 0) {
            return '';
        }

        try {
            $info = ilCalendarCategories::_getInstance()->getCategoryInfo($category_id);
        } catch (Throwable) {
            return '';
        }

        $title = trim((string) ($info['title'] ?? ''));

        if ($title === '') {
            return '';
        }

        // A personal calendar is called whatever the user called it and needs no further
        // explanation; an object's calendar is worth naming by its object type, because "Fortbildung"
        // could be a course, a group or a session.
        if ((int) ($info['type'] ?? 0) === ilCalendarCategory::TYPE_OBJ) {
            $type = (string) ($info['obj_type'] ?? '');
            $lng = $this->dic->language();

            if ($type !== '' && $lng->exists('obj_' . $type)) {
                return $lng->txt('obj_' . $type) . ' "' . $title . '"';
            }
        }

        return $title;
    }

    /**
     * The link to the course, group or session an appointment belongs to, when there is one.
     *
     * Appointments have no page of their own worth linking to - the calendar modal is not a URL a
     * reader can be sent to - but the object behind them has, and that is what somebody asking
     * "where is that?" wants. A personal appointment has no object and gets no link.
     */
    private function objectLink(int $category_id): string
    {
        if ($category_id === 0) {
            return '';
        }

        try {
            $info = ilCalendarCategories::_getInstance()->getCategoryInfo($category_id);

            if ((int) ($info['type'] ?? 0) !== ilCalendarCategory::TYPE_OBJ) {
                return '';
            }

            $ref_id = (int) ($info['source_ref_id'] ?? 0);

            if ($ref_id === 0 || !$this->dic->access()->checkAccessOfUser($this->dic->user()->getId(), 'read', '', $ref_id)) {
                return '';
            }

            return (string) ilLink::_getLink($ref_id, (string) ($info['obj_type'] ?? ''));
        } catch (Throwable) {
            return '';
        }
    }

    private function shorten(string $text, int $length): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return mb_substr($text, 0, $length) . '...';
    }
}
