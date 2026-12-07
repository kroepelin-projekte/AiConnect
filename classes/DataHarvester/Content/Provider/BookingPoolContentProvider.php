<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A booking pool: what can be booked in it.
 *
 * `booking_object.pool_id` is the object id and holds the bookable objects with their descriptions;
 * `booking_schedule.pool_id` holds the schedules, whose names ("Werktags vormittags") are often how
 * people refer to availability.
 *
 * ## What is left out
 *
 * The reservations (`booking_reservation`). Who booked what, and when, is personal data and changes
 * by the minute - neither of which belongs in an hourly-rebuilt semantic index. This answers "was
 * kann ich buchen", not "was ist frei".
 */
final class BookingPoolContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'book';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $type = $obj->getType();
        $obj_id = $obj->getId();

        $raw_content = $this->initObjectContent($obj);

        $objects = $this->getBookableObjects($obj_id);
        if ($objects !== '') {
            $raw_content .= "Content: {$objects}\n";
        }

        $schedules = $this->getSchedules($obj_id);
        if ($schedules !== []) {
            $raw_content .= "Zeitfenster:\n";
            foreach ($schedules as $schedule) {
                $raw_content .= '- ' . $schedule . "\n";
            }
        }

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $obj->getTitle(),
            description: $obj->getDescription(),
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    private function getBookableObjects(int $obj_id): string
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT title, description FROM booking_object WHERE pool_id = %s ORDER BY title, booking_object_id',
            ['integer'],
            [$obj_id],
        );

        $max_chars = $this->getMaxContentChars();
        $text = '';

        while ($row = $db->fetchAssoc($set)) {
            if ($max_chars > 0 && mb_strlen($text) >= $max_chars) {
                break;
            }

            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $text .= '## ' . $title . "\n" . trim((string) ($row['description'] ?? '')) . "\n\n";
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function getSchedules(int $obj_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT title FROM booking_schedule WHERE pool_id = %s ORDER BY title, booking_schedule_id',
            ['integer'],
            [$obj_id],
        );

        $schedules = [];
        while ($row = $db->fetchAssoc($set)) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title !== '') {
                $schedules[] = $title;
            }
        }

        return $schedules;
    }

    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return $this->hashText(
            $this->getBookableObjects($obj_id) . "\n" . implode("\n", $this->getSchedules($obj_id)),
        );
    }
}
