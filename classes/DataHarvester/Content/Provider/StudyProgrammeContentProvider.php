<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A study programme: which modules it is made of, and what they are worth.
 *
 * ## The shape of the data
 *
 * A programme is a tree of `prg` objects in the repository - a node's sub-programmes are its
 * children - and `prg_settings` carries each node's points and status. The title and description
 * are ordinary `object_data`; `prg_translations` belongs to programme *types*, not to the programme
 * itself, and is not read here.
 *
 * ## Structure, not prose
 *
 * This is the one Tier 2 type with almost no running text, and it is still worth indexing: the
 * question it answers is "welche Module gehören zu X und wie viele Punkte bringen sie", and that is
 * answerable from the list of children and nothing else. Each node is one document listing its
 * direct children, so a programme three levels deep produces three levels of documents, each
 * naming the level below it.
 *
 * ## Draft nodes are listed nowhere
 *
 * A node whose status is `STATUS_DRAFT` is not offered to users, so it does not appear in its
 * parent's list. It is still indexed as an object in its own right, where `ilAccess` decides who
 * may see it - the same treatment offline objects get.
 */
final class StudyProgrammeContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'prg';

    /** `ilStudyProgrammeSettings::STATUS_DRAFT`, duplicated so this provider needs no core class. */
    private const int STATUS_DRAFT = 10;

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

        $points = $this->getOwnPoints($obj_id);
        if ($points !== null) {
            $raw_content .= "Punkte: {$points}\n";
        }

        $modules = $this->getModules($ref_id);
        if ($modules !== '') {
            $raw_content .= "Module:\n{$modules}";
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

    private function getOwnPoints(int $obj_id): ?int
    {
        $db = $this->dic->database();
        $set = $db->queryF('SELECT points FROM prg_settings WHERE obj_id = %s', ['integer'], [$obj_id]);
        $row = $db->fetchAssoc($set);

        return $row === null || $row === false ? null : (int) $row['points'];
    }

    /**
     * The direct children of this node, with their points, in tree order.
     *
     * A child that is not a programme - a course assigned into the programme, say - is listed by
     * title and type without points, because points are a programme node's property.
     */
    private function getModules(int $ref_id): string
    {
        $text = '';

        foreach ($this->getChildObjects($ref_id) as $child) {
            if ($child['title'] === '') {
                continue;
            }

            if ($child['type'] === self::TYPE) {
                $settings = $this->getSettings($child['obj_id']);
                if ((int) ($settings['status'] ?? 0) === self::STATUS_DRAFT) {
                    continue;
                }

                $text .= '- ' . $child['title'] . ' (' . ((string) ($settings['points'] ?? '0')) . " Punkte)\n";
                continue;
            }

            $text .= '- ' . $child['title'] . ' (' . $this->getTypeName($child['type']) . ")\n";
        }

        return $text;
    }

    /**
     * @return array{points?: string, status?: string}
     */
    private function getSettings(int $obj_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT points, status FROM prg_settings WHERE obj_id = %s',
            ['integer'],
            [$obj_id],
        );

        return $db->fetchAssoc($set) ?: [];
    }

    /**
     * `prg_settings.last_change` covers this node's own points and status, but not those of its
     * children - and the children are most of what the document says. The whole rendered list is
     * therefore hashed, which also catches a child being added, removed, renamed or reordered.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return $this->hashText(((string) $this->getOwnPoints($obj_id)) . "\n" . $this->getModules($ref_id));
    }
}
