<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

final class ContentPageContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'copa';
    /** The COPage parent type this object's page is stored under. */
    private const string PAGE_PARENT_TYPE = 'copa';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $title = $obj->getTitle();
        $description = $obj->getDescription();
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        // Object specific content. A content page's own page is stored under the COPage
        // parent type `copa`, with page_id = parent_id = the object id.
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
