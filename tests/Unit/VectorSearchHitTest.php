<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Search\VectorSearchHit;
use PHPUnit\Framework\TestCase;

/**
 * What a consumer shows and where it sends the user, now that a hit can be a part of an object
 * rather than the object itself.
 *
 * The two methods exist so that no consumer has to write the fallback by hand. Every one that did
 * would get it subtly wrong in the same place: a sub title that is present but empty - a wiki page
 * without a title - which has to behave like an absent one rather than produce a trailing
 * separator or a link to nowhere.
 */
final class VectorSearchHitTest extends TestCase
{
    private function hit(?string $sub_title, ?string $sub_url): VectorSearchHit
    {
        return new VectorSearchHit(
            ref_id: 367,
            obj_id: 871,
            type: 'wiki',
            type_name: 'Wiki',
            title: 'Backwiki',
            description: '',
            url: 'http://example.org/goto.php/wiki/367',
            score: 0.7,
            chunk_text: 'Die Haube aus Eischnee.',
            sub_title: $sub_title,
            sub_url: $sub_url,
        );
    }

    public function testAPartIsShownUnderItsObject(): void
    {
        $hit = $this->hit('Baiserhaube', 'http://example.org/goto.php?target=wiki_367_Baiserhaube');

        self::assertSame('Backwiki > Baiserhaube', $hit->displayTitle());
        self::assertSame('http://example.org/goto.php?target=wiki_367_Baiserhaube', $hit->targetUrl());
    }

    /**
     * A hit from a type that is one document, and every hit indexed before sub-documents existed.
     */
    public function testAWholeObjectIsUnchanged(): void
    {
        $hit = $this->hit(null, null);

        self::assertSame('Backwiki', $hit->displayTitle());
        self::assertSame('http://example.org/goto.php/wiki/367', $hit->targetUrl());
    }

    /**
     * A wiki page can exist without a title, and a part can fail to produce a deep link. Neither
     * may leak into what the user sees.
     */
    public function testAnEmptyPartFallsBackToTheObject(): void
    {
        $hit = $this->hit('', '');

        self::assertSame('Backwiki', $hit->displayTitle());
        self::assertSame('http://example.org/goto.php/wiki/367', $hit->targetUrl());
    }

    public function testATitledPartWithoutALinkStillOpensItsObject(): void
    {
        $hit = $this->hit('Baiserhaube', null);

        self::assertSame('Backwiki > Baiserhaube', $hit->displayTitle());
        self::assertSame('http://example.org/goto.php/wiki/367', $hit->targetUrl());
    }
}
