<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use DateTimeImmutable;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use Throwable;

/**
 * "Was steht für mich an?" - and, the question this was actually built for, *"wo finde ich den Test,
 * den ich heute schreiben muss?"*
 *
 * That question had no answer before. The page finder knows pages and not content; the calendar only
 * knows what somebody entered as an appointment, and a test with an examination period creates
 * none; the learning progress knows a test's status and not its dates; and the similarity search
 * finds the test by what is written in it, to which "heute" means nothing. The date was in ILIAS all
 * along, in a place no tool looked.
 *
 * Overdue entries are included on purpose - a deadline that has passed is the one a person most
 * needs to be told about. With one honest gap: **ILIAS's own to-do list does not contain missed
 * exercise deadlines**, because the query behind it only returns what can still be submitted. That
 * is what the person sees on their dashboard too, so this tool shows the same and no more; the
 * overdue entries it does show are the availability and examination periods, which it works out
 * itself.
 */
final class DueItemsTool
{
    private const int DEFAULT_DAYS_AHEAD = 30;
    private const int DEFAULT_DAYS_BACK = 14;
    private const int MAX_DAYS = 366;
    private const int MAX_REPORTED = 40;

    private Container $dic;

    public function __construct()
    {
        global $DIC;

        $this->dic = $DIC;
    }

    /**
     * What is due for the asking user, overdue entries included.
     *
     * @param int $days_ahead How many days from today to look forward. 30 by default, 366 at most.
     * @param int $days_back How many days back to include, so that missed and just-expired dates are visible. 14 by default.
     */
    public function __invoke(int $days_ahead = self::DEFAULT_DAYS_AHEAD, int $days_back = self::DEFAULT_DAYS_BACK): string
    {
        try {
            return $this->collect(
                max(0, min(self::MAX_DAYS, $days_ahead)),
                max(0, min(self::MAX_DAYS, $days_back)),
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect due items tool failed: ' . $e->getMessage());

            return 'What is due could not be read.';
        }
    }

    private function collect(int $days_ahead, int $days_back): string
    {
        $readable = ReadableDate::forCurrentUser();
        $zone = $readable->zone();
        $now = new DateTimeImmutable('now', $zone);
        $today = new DateTimeImmutable('today', $zone);

        $from = $today->modify('-' . $days_back . ' days');
        // Through the end of the last day asked for, not its midnight: an examination period that
        // closes today at 23:59 is the single most likely thing anybody asks about.
        $until = $today->modify('+' . ($days_ahead + 1) . ' days')->modify('-1 second');

        $items = (new DueItemCatalogue($this->dic))->between($from->getTimestamp(), $until->getTimestamp());

        if ($items === []) {
            return 'Nothing is due for the asking user between ' . $readable->shortDate($from)
                . ' and ' . $readable->shortDate($until) . '.';
        }

        $lines = [];
        foreach (array_slice($items, 0, self::MAX_REPORTED) as $item) {
            $lines[] = $this->line($item, $readable, $zone, $now);
        }

        if (count($items) > self::MAX_REPORTED) {
            $lines[] = '(' . (count($items) - self::MAX_REPORTED)
                . ' further entries in this period are not listed; ask for a shorter period)';
        }

        return 'Due for the asking user, ' . $readable->shortDate($from) . ' to '
            . $readable->shortDate($until) . ":\n" . implode("\n", $lines);
    }

    private function line(DueItem $item, ReadableDate $readable, \DateTimeZone $zone, DateTimeImmutable $now): string
    {
        $moment = (new DateTimeImmutable('@' . $item->moment))->setTimezone($zone);

        $parts = [
            '- ' . $readable->shortDateTime($moment) . ' (' . $this->distance($item, $moment, $now) . ')',
            '"' . $item->title . '" (' . $item->type_name . ')',
            $item->reason(),
        ];

        if ($item->path !== '') {
            $parts[] = 'path: ' . $item->path;
        }

        if ($item->url !== '') {
            $parts[] = 'link: ' . $item->url;
        }

        return implode(', ', $parts);
    }

    /**
     * How far away the moment is, in words.
     *
     * The absolute date is on the line as well, so this is not the information but the emphasis: a
     * model reading "OVERDUE by 3 days" writes a different sentence from one reading a date it
     * would first have to compare against today - and comparing dates is the thing it gets wrong.
     *
     * A date in the past means two different things depending on what it is. A deadline that has
     * passed is *overdue*; an availability that **began** in the past has simply started and is
     * running, and calling that overdue would have the model warn people about courses that are
     * open.
     */
    private function distance(DueItem $item, DateTimeImmutable $moment, DateTimeImmutable $now): string
    {
        $seconds = $moment->getTimestamp() - $now->getTimestamp();
        // Whole calendar days apart, not 24-hour blocks: "tomorrow 08:00" is tomorrow even when it
        // is less than a day away. Positive when the moment is in the past.
        $days = (int) $moment->setTime(0, 0)->diff($now->setTime(0, 0))->format('%r%a');

        if ($seconds >= 0) {
            return match (true) {
                $days === 0 => 'TODAY',
                $days === -1 => 'tomorrow',
                default => 'in ' . abs($days) . ' days',
            };
        }

        $started = in_array($item->kind, [DueItem::KIND_AVAILABLE_FROM, DueItem::KIND_TEST_FROM], true);

        if ($started) {
            return match (true) {
                $days === 0 => 'started earlier today',
                $days === 1 => 'started yesterday',
                default => 'started ' . $days . ' days ago',
            };
        }

        return match (true) {
            $days === 0 => 'OVERDUE, earlier today',
            $days === 1 => 'OVERDUE since yesterday',
            default => 'OVERDUE by ' . $days . ' days',
        };
    }
}
