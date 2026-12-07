<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A survey: what it is, and the text that frames it.
 *
 * `svy_svy.obj_fi` is the object id; `introduction` and `outro` are the texts shown before and
 * after taking part. Both are HTML from a rich text editor and are normalized with the rest of the
 * document.
 *
 * ## What is deliberately left out
 *
 * **The answers, always** - a survey's whole promise is that what people said is aggregated, often
 * anonymously, and an index that could be asked about individual responses breaks that promise
 * outright. The **questions** are left out too, which is a weaker case but the same shape as the
 * decision made for tests: a question list invites the index to be treated as the instrument
 * itself, and a survey is found by what it is about, which is the title, the description and the
 * introduction.
 */
final class SurveyContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'svy';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $type = $obj->getType();
        [$introduction, $outro] = $this->getFramingText($obj->getId());

        $raw_content = $this->initObjectContent($obj);

        if ($introduction !== '') {
            $raw_content .= "Einleitung: {$introduction}\n\n";
        }

        if ($outro !== '') {
            $raw_content .= "Abschluss: {$outro}\n";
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

    /**
     * @return array{0: string, 1: string} introduction and outro, in that order
     */
    private function getFramingText(int $obj_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT introduction, outro FROM svy_svy WHERE obj_fi = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        return [
            trim((string) ($row['introduction'] ?? '')),
            trim((string) ($row['outro'] ?? '')),
        ];
    }

    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return $this->hashText(implode("\n", $this->getFramingText($obj_id)));
    }
}
