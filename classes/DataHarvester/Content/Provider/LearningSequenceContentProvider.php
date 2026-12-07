<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A learning sequence, as its framing text and the ordered list of its steps.
 *
 * ## The shape of the data
 *
 * A learning sequence has two COPage pages rather than one - an intro (`lsoi`) and an extro
 * (`lsoe`) - and for both the page id is the object id, which is what
 * `LSOMigratePageIdsIntro`/`Extro` set them to. `lso_settings` additionally holds a plain-text
 * `abstract` and `extro`, the short versions shown in the overview.
 *
 * ## Why the list of steps is the point
 *
 * The intro page says what the sequence is about; the sequence itself *is* the order of its items,
 * and that order is the answer to "wie läuft X ab" - a question the pages alone cannot answer. The
 * items are children of the object in the repository tree and are listed in tree order, which is
 * the order a learner walks them in.
 *
 * Listing the children's titles is safe for the same reason a container's page is: they are inside
 * this object and the sequence shows them to anyone who may read it. This is not the web link case,
 * where a target may be any object anywhere in the repository.
 */
final class LearningSequenceContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'lso';

    /** Both COPage parent types a learning sequence keeps pages under, intro first. */
    private const array PAGE_PARENT_TYPES = ['lsoi', 'lsoe'];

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

        [$abstract, $extro] = $this->getSettingsText($obj_id);
        if ($abstract !== '') {
            $raw_content .= "Einleitung: {$abstract}\n\n";
        }

        $intro = $this->getPageContent($ref_id, self::PAGE_PARENT_TYPES[0]);
        if (trim($intro) !== '') {
            $raw_content .= "Content: {$intro}\n";
        }

        $steps = $this->getSteps($ref_id);
        if ($steps !== '') {
            $raw_content .= "Ablauf:\n{$steps}\n";
        }

        $outro = $this->getPageContent($ref_id, self::PAGE_PARENT_TYPES[1]);
        if (trim($outro) !== '') {
            $raw_content .= "Abschluss: {$outro}\n";
        }

        if ($extro !== '') {
            $raw_content .= "Abschlusstext: {$extro}\n";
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
     * The items of the sequence, in the order a learner walks them, as a numbered list.
     *
     * Numbered rather than bulleted because the order carries meaning here - "was kommt nach dem
     * Test" is answerable from a numbered list and not from a set.
     */
    private function getSteps(int $ref_id): string
    {
        $steps = '';
        $position = 0;

        foreach ($this->getChildObjects($ref_id) as $child) {
            if ($child['title'] === '') {
                continue;
            }

            $steps .= ++$position . '. ' . $child['title']
                . ' (' . $this->getTypeName($child['type']) . ")\n";
        }

        return $steps;
    }

    /**
     * @return array{0: string, 1: string} the plain-text abstract and extro, in that order
     */
    private function getSettingsText(int $obj_id): array
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT abstract, extro FROM lso_settings WHERE obj_id = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        return [
            trim((string) ($row['abstract'] ?? '')),
            trim((string) ($row['extro'] ?? '')),
        ];
    }

    protected function pageParentTypes(): array
    {
        return self::PAGE_PARENT_TYPES;
    }

    /**
     * The generic signature, plus the settings text and the list of items.
     *
     * Neither is in `page_object`: `lso_settings` has no timestamp, and adding, removing, renaming
     * or reordering an item changes the tree and nothing the generic signature reads - while the
     * order is the most characteristic thing this object contributes. The rendered list is hashed
     * rather than rebuilt from the raw rows, so the hash cannot drift away from the text.
     *
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        [$abstract, $extro] = $this->getSettingsText($obj_id);

        return parent::contentSignature($ref_id, $obj_id)
            . '#' . $this->hashText($abstract . "\n" . $extro . "\n" . $this->getSteps($ref_id));
    }
}
