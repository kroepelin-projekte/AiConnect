<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Tools\BuiltIn\Page;
use AiConnect\Tools\BuiltIn\PageSearch;
use PHPUnit\Framework\TestCase;

/**
 * The scoring behind the page finder - the one part of it with no ILIAS in it, and the part that
 * was wrong in production.
 *
 * The first version of this tool answered *"wo ist die Benutzerverwaltung?"* with
 * **Benutzerkontakte**, confidently and with a link. The page meant is called *ILIAS-Konten*, and
 * the word "Benutzerverwaltung" does not occur anywhere in ILIAS's language files - so the only
 * thing the two shared was that "Benutzer" is a substring of the wrong title. Every case below is
 * one of the things that had to become true for that answer to change, written down so it cannot
 * quietly stop being true.
 */
final class PageSearchTest extends TestCase
{
    private PageSearch $search;

    protected function setUp(): void
    {
        $this->search = new PageSearch();
    }

    /**
     * The administration of this installation, as ILIAS words it. The German is the point: these
     * are the actual titles and descriptions, not invented fixtures.
     *
     * @return list<Page>
     */
    private function pages(): array
    {
        return [
            new Page(
                Page::AREA_ADMINISTRATION,
                'Benutzerkontakte',
                'Administration für Benutzerkontakte',
                'https://example.org/64',
            ),
            new Page(
                Page::AREA_ADMINISTRATION,
                'ILIAS-Konten',
                'Verwaltung der Anmeldekonten für ILIAS',
                'https://example.org/7',
                'Benutzerverwaltung Benutzerkonten Benutzer Account User',
            ),
            new Page(
                Page::AREA_ADMINISTRATION,
                'Benachrichtigungen',
                'Verwaltung der Benachrichtigungen',
                'https://example.org/83',
            ),
            new Page(
                Page::AREA_ADMINISTRATION,
                'Rollen',
                'Rollenverwaltung',
                'https://example.org/8',
                'Berechtigungen Rechte',
            ),
            new Page(
                Page::AREA_ADMINISTRATION,
                'Suche',
                'Einstellungen zur systemweiten Suche, Personensuche und Volltextsuche (Lucene)',
                'https://example.org/22',
            ),
            new Page(
                Page::AREA_MENU,
                'Private Notizen',
                '',
                'https://example.org/notes',
            ),
        ];
    }

    /**
     * @param list<Page> $pages
     *
     * @return list<string>
     */
    private function titles(array $pages): array
    {
        return array_map(static fn(Page $page): string => $page->title, $pages);
    }

    public function testTheReportedFailureIsAnsweredWithTheRightPageAlone(): void
    {
        $this->assertSame(
            ['ILIAS-Konten'],
            $this->titles($this->search->matching($this->pages(), 'Benutzerverwaltung')),
        );
    }

    public function testTheWholeQuestionAnswersAsItsOneMeaningfulWord(): void
    {
        // The model passes the user's sentence through; the scaffolding has to fall away.
        $this->assertSame(
            ['ILIAS-Konten'],
            $this->titles($this->search->matching($this->pages(), 'wo ist die Benutzerverwaltung')),
        );
    }

    public function testAQueryWordIsFoundInsideALongerWordOfThePage(): void
    {
        // "Konten" lives inside "Anmeldekonten" - and inside the hyphenated title, which is why a
        // hyphen has to separate words like a space does.
        $this->assertSame(
            ['ILIAS-Konten'],
            $this->titles($this->search->matching($this->pages(), 'Konten')),
        );
    }

    public function testAWordOfThePageIsFoundInsideALongerQueryWord(): void
    {
        // Nothing carries "Servicekonten", so only the weak direction can match: the page's
        // "Konten" inside the query. Weak is still an answer when there is no better one.
        $this->assertSame(
            ['ILIAS-Konten'],
            $this->titles($this->search->matching($this->pages(), 'Servicekonten')),
        );
    }

    public function testATitleCountsForMoreThanADescription(): void
    {
        $matches = $this->titles($this->search->matching($this->pages(), 'Rollen'));

        $this->assertNotSame([], $matches);
        $this->assertSame('Rollen', $matches[0]);
    }

    public function testKeywordsAreSearchedAlthoughTheyAreNeverPrinted(): void
    {
        // "Berechtigungen" is nowhere in the title or the description of the roles page.
        $this->assertSame(
            ['Rollen'],
            $this->titles($this->search->matching($this->pages(), 'Berechtigungen')),
        );
    }

    public function testAQueryOfNothingButScaffoldingMatchesNothing(): void
    {
        // Not an accident: the caller answers this with the list of all pages, which is the right
        // answer to "zeig mir die Einstellungen".
        $this->assertSame([], $this->search->matching($this->pages(), 'wo stelle ich die Einstellungen ein'));
        $this->assertSame([], $this->search->matching($this->pages(), '   '));
    }

    public function testAdministrationIsScaffoldingAndDoesNotDragInEveryPage(): void
    {
        // Half the descriptions say "Administration". Before it became a stopword, "user
        // administration" returned a third of the installation.
        $this->assertSame(
            ['ILIAS-Konten'],
            $this->titles($this->search->matching($this->pages(), 'user administration')),
        );
    }

    public function testWeakMatchesSurviveWhenThereIsNothingBetter(): void
    {
        // "Volltextsuchindex" carries no page's word except through the weak direction, and the
        // answer is still better than none.
        $matches = $this->titles($this->search->matching($this->pages(), 'Personensucheingabe'));

        $this->assertContains('Suche', $matches);
    }

    public function testTheSameQueryAnswersTheSameWayTwice(): void
    {
        $first = $this->titles($this->search->matching($this->pages(), 'Verwaltung der Konten'));
        $second = $this->titles($this->search->matching($this->pages(), 'Verwaltung der Konten'));

        $this->assertSame($first, $second);
    }

    public function testShortTechnicalTermsAreNotThrownAway(): void
    {
        $pages = [...$this->pages(), new Page(Page::AREA_ADMINISTRATION, 'LTI', 'Learning Tools Interoperability', 'https://example.org/68')];

        $this->assertSame(['LTI'], $this->titles($this->search->matching($pages, 'LTI')));
    }
}
