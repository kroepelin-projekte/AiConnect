<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A session (Sitzung): when it happens, where, and what it is about.
 *
 * ## The shape of the data
 *
 * `event` holds the session's own settings - the room, the tutor, the free-text details - keyed by
 * `obj_id`. The dates live in `event_appointment`, whose `event_id` column is **the session's
 * obj_id**, not `event.event_id`; `ilObjSession::initAppointments()` reads it that way and so does
 * this provider.
 *
 * ## Why a session is worth indexing at all
 *
 * It carries less text than anything else the harvester walks, and it is still the object people
 * search for most concretely: they know roughly when something was and want to find it again. That
 * only works if the date is part of the indexed *text*, because a vector search matches words, not
 * calendar arithmetic - so the appointment is written out in full rather than left as a timestamp.
 *
 * ## What is deliberately left out
 *
 * The tutor's name, e-mail address and telephone number. They are personal data, and while the
 * session page shows them to anyone who may read it, an index feeding a chatbot is a different
 * thing from a page somebody opened on purpose: it invites questions that are really about the
 * person rather than about the session. The same line is drawn for blog authors elsewhere in the
 * plan.
 */
final class SessionContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'sess';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $obj_id = $obj->getId();
        $type = $obj->getType();
        $appointments = $this->getAppointments($obj_id);

        $title = $this->presentationTitle($obj->getTitle(), $appointments);
        $description = $obj->getDescription();

        // The header carries $title, not the object's own: a session may have none, and then the
        // date is what it is known by.
        $raw_content = $this->initObjectContent($obj, $title);

        if ($appointments !== []) {
            foreach ($appointments as $appointment) {
                $raw_content .= "Termin: {$appointment}\n";
            }
            $raw_content .= "\n";
        }

        $raw_content .= $this->getSessionDetails($obj_id);

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $title,
            description: $description,
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    /**
     * What to call a session in a search result.
     *
     * A session is allowed to have no title at all - ILIAS then shows its date instead, which is
     * what `ilObjSession::getPresentationTitle()` does. Without this a search would return a hit
     * with an empty heading, and the user would have no way to tell one session from another.
     *
     * `getPresentationTitle()` itself is not used because it renders through `ilDatePresentation`,
     * which has relative dates switched on by default: a session tomorrow would be titled "Morgen",
     * and the same object would produce different text - and therefore a different content hash and
     * a new embedding - every single day.
     *
     * @param list<string> $appointments
     */
    private function presentationTitle(string $title, array $appointments): string
    {
        $title = trim($title);
        if ($title !== '') {
            return $title;
        }

        return $appointments[0] ?? $this->getTypeName(self::TYPE);
    }

    /**
     * The room and the free-text details, as far as they are filled in.
     *
     * "Ort" rather than "Location" because the header already uses `Location:` for the object's
     * place in the repository tree, and the two would be impossible to tell apart.
     */
    private function getSessionDetails(int $obj_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT location, details FROM event WHERE obj_id = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        $text = '';

        $location = trim((string) ($row['location'] ?? ''));
        if ($location !== '') {
            $text .= "Ort: {$location}\n";
        }

        // "Details" rather than the "Content:" the other providers use: that label is stripped
        // from the result snippet only where it stands directly after the header, and here the
        // appointment comes first - so it would be left in the snippet for the user to read.
        $details = trim((string) ($row['details'] ?? ''));
        if ($details !== '') {
            $text .= "Details: {$details}\n";
        }

        return $text;
    }

    /**
     * Every appointment of the session, oldest first, each as one readable line.
     *
     * @return list<string>
     */
    private function getAppointments(int $obj_id): array
    {
        $db = $this->dic->database();

        // event_appointment.event_id holds the session's obj_id - see the class comment.
        $set = $db->queryF(
            'SELECT e_start, e_end, fulltime FROM event_appointment'
            . ' WHERE event_id = %s ORDER BY e_start',
            ['integer'],
            [$obj_id],
        );

        $appointments = [];
        while ($row = $db->fetchAssoc($set)) {
            $appointment = $this->formatAppointment(
                (string) ($row['e_start'] ?? ''),
                (string) ($row['e_end'] ?? ''),
                (bool) ($row['fulltime'] ?? false),
            );

            if ($appointment !== '') {
                $appointments[] = $appointment;
            }
        }

        return $appointments;
    }

    /**
     * One appointment as a line of German text, in both the numeric and the written form.
     *
     * Both forms are there because both are searched for: somebody looking for a session either
     * types `15.09.2025` or writes "im September". The written month name comes from ILIAS's own
     * language variables, so it follows the installation language rather than PHP's locale.
     *
     * A timed appointment is stored in UTC and converted to the calendar's default time zone, which
     * is the zone the session was entered in and the one the interface shows. A full-day appointment
     * carries no time of day, so it is read as-is: shifting it between zones could only move it onto
     * the wrong date.
     */
    private function formatAppointment(string $start, string $end, bool $fullday): string
    {
        if ($start === '') {
            return '';
        }

        try {
            $utc = new \DateTimeZone('UTC');
            $from = new \DateTimeImmutable($start, $utc);
            $to = new \DateTimeImmutable($end === '' ? $start : $end, $utc);

            if (!$fullday) {
                $zone = new \DateTimeZone($this->defaultTimeZone());
                $from = $from->setTimezone($zone);
                $to = $to->setTimezone($zone);
            }
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect SessionContentProvider: unreadable appointment "%s"-"%s": %s',
                $start,
                $end,
                $e->getMessage(),
            ));

            return '';
        }

        $same_day = $from->format('Y-m-d') === $to->format('Y-m-d');

        if ($fullday) {
            return $same_day
                ? $this->formatDate($from)
                : $this->formatDate($from) . ' - ' . $this->formatDate($to);
        }

        if ($same_day) {
            return $this->formatDate($from)
                . ', ' . $from->format('H:i') . ' - ' . $to->format('H:i') . ' Uhr';
        }

        return $this->formatDate($from) . ', ' . $from->format('H:i')
            . ' - ' . $this->formatDate($to) . ', ' . $to->format('H:i') . ' Uhr';
    }

    private function formatDate(\DateTimeImmutable $date): string
    {
        $numeric = $date->format('d.m.Y');
        $month = $this->monthName((int) $date->format('n'));

        return $month === ''
            ? $numeric
            : $numeric . ' (' . (int) $date->format('j') . '. ' . $month . ' ' . $date->format('Y') . ')';
    }

    private function monthName(int $month): string
    {
        $key = sprintf('month_%02d_long', $month);
        $lng = $this->dic->language();

        return $lng->exists($key) ? $lng->txt($key) : '';
    }

    private function defaultTimeZone(): string
    {
        try {
            $zone = \ilCalendarSettings::_getInstance()->getDefaultTimeZone();
        } catch (\Throwable) {
            $zone = '';
        }

        return $zone === '' ? 'UTC' : $zone;
    }

    /**
     * Built from the appointments and the `event` row, both hashed by value.
     *
     * Neither table has a timestamp of its own, and neither is covered by what the generic part of
     * the hash can see. An appointment is written by `ilSessionAppointment::update()`, which
     * touches nothing else at all - so without this a rescheduled session would keep its old date
     * in the index for good.
     *
     * The room and the details are hashed here too, although `ilObjSession::update()` does call
     * `ilObject::update()` and therefore does move `object_data.last_update`. Depending on that
     * would make this correct only for as long as every path that writes the `event` table
     * remembers to update the object as well - and an indexed value that silently stops being
     * refreshed is the failure this whole mechanism is meant to prevent. Two small reads of an
     * indexed row per session are cheap next to instantiating `ilObjSession`, which is what the
     * source hash exists to avoid.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT e_start, e_end, fulltime FROM event_appointment'
            . ' WHERE event_id = %s ORDER BY e_start',
            ['integer'],
            [$obj_id],
        );

        $parts = [];
        while ($row = $db->fetchAssoc($set)) {
            $parts[] = ((string) ($row['e_start'] ?? ''))
                . '/' . ((string) ($row['e_end'] ?? ''))
                . '/' . ((string) ($row['fulltime'] ?? '0'));
        }

        $set = $db->queryF(
            'SELECT location, details FROM event WHERE obj_id = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];
        $parts[] = (string) ($row['location'] ?? '');
        $parts[] = (string) ($row['details'] ?? '');

        return $this->hashText(implode('|', $parts));
    }
}
