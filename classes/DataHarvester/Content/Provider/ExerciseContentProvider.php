<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * An exercise: what it asks people to do.
 *
 * `exc_data.obj_id` holds the exercise's own instruction, `exc_assignment.exc_id` the assignments
 * with their titles and instructions, ordered by `order_nr` - the order they are presented in.
 *
 * ## Submissions are never indexed
 *
 * Not the files, not the texts, not the names. A submission is a person's work handed to a tutor,
 * and the whole point of the exercise object is that it is seen by the people who grade it. Nothing
 * in this provider reads `exc_returned` or anything downstream of it, and nothing should.
 */
final class ExerciseContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'exc';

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

        $instruction = $this->getInstruction($obj_id);
        if ($instruction !== '') {
            $raw_content .= "Einleitung: {$instruction}\n\n";
        }

        $assignments = $this->getAssignments($obj_id);
        if ($assignments !== '') {
            $raw_content .= "Content: {$assignments}\n";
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

    private function getInstruction(int $obj_id): string
    {
        $db = $this->dic->database();
        $set = $db->queryF('SELECT instruction FROM exc_data WHERE obj_id = %s', ['integer'], [$obj_id]);
        $row = $db->fetchAssoc($set) ?: [];

        return trim((string) ($row['instruction'] ?? ''));
    }

    /**
     * Every assignment as a heading followed by its instruction, in presentation order.
     */
    private function getAssignments(int $obj_id): string
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT title, instruction FROM exc_assignment WHERE exc_id = %s ORDER BY order_nr, id',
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

            $text .= '## ' . $title . "\n" . trim((string) ($row['instruction'] ?? '')) . "\n\n";
        }

        return $text;
    }

    /**
     * `exc_assignment` has a `time_stamp`, but it is the deadline rather than a modification time,
     * so it says nothing about the text. Both tables are therefore hashed by value; an exercise has
     * a handful of assignments, not thousands.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return $this->hashText($this->getInstruction($obj_id) . "\n" . $this->getAssignments($obj_id));
    }
}
