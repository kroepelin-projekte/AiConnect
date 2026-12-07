<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\LoadedContent;
use PHPUnit\Framework\TestCase;

/**
 * The document id, which is the one string in the whole harvester that must not change shape by
 * accident.
 *
 * It is the group key of every search, the filter every delete uses, and the primary identity of a
 * point in a collection nobody wants to rebuild. Two properties are worth a test of their own:
 *
 * 1. A whole-object document keeps **exactly** the id it had before sub-documents existed. Points
 *    written by an older version carry that string in their payload, so an upgrade needs neither
 *    the collection recreated nor the index table emptied - and that promise is a string format,
 *    which is precisely the kind of thing a refactor breaks silently.
 * 2. Two parts of the same object never collide, and a part never collides with its object.
 */
final class LoadedContentTest extends TestCase
{
    private function content(?string $sub_id): LoadedContent
    {
        return new LoadedContent(
            ref_id: 367,
            obj_type: 'wiki',
            type_name: 'Wiki',
            url: 'http://example.org/goto.php/wiki/367',
            title: 'Backwiki',
            description: '',
            roles: [2],
            normalized_text: 'Text',
            content_hash: 'hash',
            sub_id: $sub_id,
        );
    }

    public function testAWholeObjectKeepsTheDocumentIdItHadBeforeSubDocuments(): void
    {
        self::assertSame('367_871_wiki', $this->content(null)->documentId(871));
    }

    public function testAPartAppendsItsOwnId(): void
    {
        self::assertSame('367_871_wiki_4711', $this->content('4711')->documentId(871));
    }

    public function testPartsAndTheirObjectAreAllDistinct(): void
    {
        $ids = [
            $this->content(null)->documentId(871),
            $this->content('1')->documentId(871),
            $this->content('2')->documentId(871),
        ];

        self::assertSame($ids, array_unique($ids));
    }

    /**
     * The same object under two references is two documents, which is right: they have different
     * paths, different permissions and different links, and the harvester walks both.
     */
    public function testTheReferenceIsPartOfTheIdentity(): void
    {
        $here = $this->content('4711')->documentId(871);

        $elsewhere = new LoadedContent(
            ref_id: 999,
            obj_type: 'wiki',
            type_name: 'Wiki',
            url: 'http://example.org/goto.php/wiki/999',
            title: 'Backwiki',
            description: '',
            roles: [2],
            normalized_text: 'Text',
            content_hash: 'hash',
            sub_id: '4711',
        );

        self::assertNotSame($here, $elsewhere->documentId(871));
    }
}
