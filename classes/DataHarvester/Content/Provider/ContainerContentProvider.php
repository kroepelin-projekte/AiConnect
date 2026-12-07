<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * Every repository container: the root node, categories, courses, groups and folders.
 *
 * They are one provider rather than five because they are one thing as far as indexing is
 * concerned. A container has a title, a description, a place in the tree, and optionally a page -
 * and that page is stored under the COPage parent type `cont` for all of them, never under the
 * object's own type. What distinguishes a course from a folder is what it *contains*, and the
 * things it contains are indexed as objects in their own right.
 *
 * Adding the next container type is one line in ObjectType and one in self::TYPES.
 */
final class ContainerContentProvider extends AbstractContentProvider
{
    /**
     * The object types this handles.
     *
     * `sess` (Sitzung) is deliberately not here despite being a container: its content is an
     * appointment rather than a page, so it earns its own provider rather than a line in this list.
     */
    private const array TYPES = [
        'root',
        'cat',
        'crs',
        'grp',
        'fold',
    ];

    /**
     * Containers keep their page under this COPage parent type, not under their own object type.
     * `copg_pobj_def` is the authoritative mapping; `ilContainerPage::getParentType()` returns it.
     */
    private const string PAGE_PARENT_TYPE = 'cont';

    public function supports(string $obj_type): bool
    {
        return in_array($obj_type, self::TYPES, true);
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $title = $obj->getTitle();
        $description = $obj->getDescription();
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        if ($type === 'root') {
            // The repository root has no title worth embedding - it is called "ILIAS" - so it gets
            // a sentence that says what it is instead. Everything else here speaks for itself.
            $raw_content .= "Dies ist die Startseite.\n";
        }

        $raw_content .= "Content: {$this->getPageContent($ref_id, self::PAGE_PARENT_TYPE)}\n";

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

    protected function pageParentTypes(): array
    {
        return [self::PAGE_PARENT_TYPE];
    }
}
