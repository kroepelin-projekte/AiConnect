<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A poll: its question and the options people can vote for.
 *
 * `il_poll.id` is the object id and holds the question; `il_poll_answer` holds the options, ordered
 * by `pos`. Votes (`il_poll_vote`) are never read - how somebody voted is the one thing a poll
 * keeps that is nobody else's business, and the result is not a fact about the world worth
 * embedding either.
 *
 * Small, harmless and complete: a poll is one question and a handful of options, which is well
 * under a single chunk.
 */
final class PollContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'poll';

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

        $question = $this->getQuestion($obj_id);
        if ($question !== '') {
            $raw_content .= "Frage: {$question}\n";
        }

        $answers = $this->getAnswers($obj_id);
        if ($answers !== []) {
            $raw_content .= "Antwortmöglichkeiten:\n";
            foreach ($answers as $answer) {
                $raw_content .= '- ' . $answer . "\n";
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

    private function getQuestion(int $obj_id): string
    {
        $db = $this->dic->database();
        $set = $db->queryF('SELECT question FROM il_poll WHERE id = %s', ['integer'], [$obj_id]);
        $row = $db->fetchAssoc($set) ?: [];

        return trim((string) ($row['question'] ?? ''));
    }

    /**
     * @return list<string>
     */
    private function getAnswers(int $obj_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT answer FROM il_poll_answer WHERE poll_id = %s ORDER BY pos, id',
            ['integer'],
            [$obj_id],
        );

        $answers = [];
        while ($row = $db->fetchAssoc($set)) {
            $answer = trim((string) ($row['answer'] ?? ''));
            if ($answer !== '') {
                $answers[] = $answer;
            }
        }

        return $answers;
    }

    /**
     * Neither table has a timestamp, so both are hashed by value. A poll is a handful of short
     * rows, which makes that cheaper than any signal that would need maintaining.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return $this->hashText($this->getQuestion($obj_id) . "\n" . implode("\n", $this->getAnswers($obj_id)));
    }
}
