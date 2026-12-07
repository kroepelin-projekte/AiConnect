<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\HarvestableTypes;
use PHPUnit\Framework\TestCase;

/**
 * Which object types the harvester walks.
 *
 * This looks like a list in a setting and is not: the same list decides what gets **removed**,
 * because `sweepOrphans()` deletes anything indexed under a type that is no longer selected. The
 * cases below are the ones where getting it wrong empties an installation's index rather than
 * merely indexing the wrong thing.
 */
final class HarvestableTypesTest extends TestCase
{
    /** @var list<string> */
    private const array CATALOGUE = ['cat', 'crs', 'wiki', 'glo', 'file'];

    public function testAnAbsentSettingMeansTheWholeCatalogue(): void
    {
        // The case that matters most: an installation harvesting happily since before this setting
        // existed. If "never configured" meant "nothing selected", the first cron run after the
        // upgrade would sweep the entire index.
        $this->assertSame(self::CATALOGUE, HarvestableTypes::resolve(null, self::CATALOGUE));
    }

    public function testAnEmptySettingMeansNothing(): void
    {
        // Distinct from the case above: the administrator opened the form and unticked everything.
        $this->assertSame([], HarvestableTypes::resolve('', self::CATALOGUE));
    }

    public function testOnlyTheSelectedTypesAreReturned(): void
    {
        $this->assertSame(['crs', 'file'], HarvestableTypes::resolve('crs,file', self::CATALOGUE));
    }

    public function testATypeThatNoLongerExistsIsDropped(): void
    {
        // A release can remove a provider, and the administrator's saved selection still names it.
        // Carrying it along would send the harvester looking for a provider that is gone.
        $this->assertSame(['wiki'], HarvestableTypes::resolve('wiki,webr,sess', self::CATALOGUE));
    }

    public function testTheResultFollowsCatalogueOrderNotTheStoredOrder(): void
    {
        // The harvester's work should be ordered the same way whatever order the form submitted.
        $this->assertSame(
            ['cat', 'wiki', 'file'],
            HarvestableTypes::resolve('file,wiki,cat', self::CATALOGUE),
        );
    }

    public function testWhitespaceAndEmptyEntriesAreIgnored(): void
    {
        $this->assertSame(['cat', 'glo'], HarvestableTypes::resolve(' cat , , glo ,', self::CATALOGUE));
    }

    public function testAnUnknownSelectionAloneYieldsNothingRatherThanEverything(): void
    {
        // The dangerous near-miss: "none of these are known" must not fall back to the catalogue,
        // which is what an `?:` in the wrong place would do.
        $this->assertSame([], HarvestableTypes::resolve('tst,frm', self::CATALOGUE));
    }

    public function testDuplicatesDoNotDuplicateTheResult(): void
    {
        $this->assertSame(['crs'], HarvestableTypes::resolve('crs,crs,crs', self::CATALOGUE));
    }
}
