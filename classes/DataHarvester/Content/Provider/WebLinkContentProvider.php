<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A web link object (Weblinks), as its list of links.
 *
 * ## The shape of the data
 *
 * `webr_items` holds one row per link: title, description, target and an `active` flag. There is no
 * COPage page anywhere in a web link object, so everything worth indexing is in that one table.
 *
 * ## Why only the active items
 *
 * An inactive link is not shown in the object, and the rule for this index is that it holds nothing
 * a user cannot see in the interface. Deactivating a link therefore has to remove it from the
 * index, which is why the count of active items is part of the source hash below.
 *
 * ## Internal links
 *
 * A link may point inside ILIAS, and then `target` is not a URL but an identifier of the form
 * `<type>|<ref_id>` - `crs|123`. Two reasons that identifier is not indexed: it is not text, so it
 * contributes nothing to an embedding, and resolving it to the target object's title would put the
 * name of an object into this document that the reader of *this* object may have no access to. The
 * item's own title and description are indexed either way; those the web link shows itself.
 */
final class WebLinkContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'webr';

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
        $raw_content .= "Content: {$this->getLinks($ref_id)}\n";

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
     * Every active link of the object: its title as a heading, then its description, then - for an
     * external link - the target URL.
     *
     * The URL is indexed because a host name is something people search for ("der Link zur
     * Bibliothek"), and because it is the one part of a link that is often more recognisable than
     * its title.
     */
    private function getLinks(int $ref_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT title, description, target, internal FROM webr_items'
            . ' WHERE webr_id = %s AND active = %s'
            . ' ORDER BY title, link_id',
            ['integer', 'integer'],
            [\ilObject::_lookupObjectId($ref_id), 1],
        );

        $max_chars = $this->getMaxContentChars();
        $text = '';

        while ($row = $db->fetchAssoc($set)) {
            if ($max_chars > 0 && mb_strlen($text) >= $max_chars) {
                break;
            }

            $link_title = trim((string) ($row['title'] ?? ''));
            if ($link_title === '') {
                continue;
            }

            $text .= '## ' . $link_title . "\n";

            $link_description = trim((string) ($row['description'] ?? ''));
            if ($link_description !== '') {
                $text .= $link_description . "\n";
            }

            $target = trim((string) ($row['target'] ?? ''));
            if ($target !== '' && !(bool) ($row['internal'] ?? false)) {
                $text .= 'URL: ' . $target . "\n";
            }

            $text .= "\n";
        }

        return $text;
    }

    /**
     * How many links the object shows, how many it has at all, and when one of them last changed.
     *
     * `ilWebLinkDatabaseRepository::updateItem()` maintains `webr_items.last_update`, so an edit to
     * a link is visible here. The two counts cover what a timestamp cannot: the active one catches
     * a link being switched off, the total one catches a link being deleted - a deletion can lower
     * the maximum timestamp or leave it alone, so it is not something MAX() can be trusted to show.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT COUNT(*) AS items, SUM(active) AS active_items, MAX(last_update) AS newest'
            . ' FROM webr_items WHERE webr_id = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        return ((string) ($row['active_items'] ?? '0'))
            . '/' . ((string) ($row['items'] ?? '0'))
            . '@' . ((string) ($row['newest'] ?? ''));
    }
}
