<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\ImageGeneration\Bridge\ImageModelCatalog;
use AiConnect\ImageGeneration\ImageBudgetStatus;
use AiConnect\ImageGeneration\ImageRequest;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * What the two curated image models accept, read from the catalogue - the check that runs before a
 * request is sent, so that nothing invalid is ever paid for - and what a status says is left.
 */
final class ImageConstraintsTest extends TestCase
{
    public function testFluxSchnellTakesOnePictureInOneOfThreeSizes(): void
    {
        $c = (new ImageModelCatalog())->constraintsFor('black-forest-labs/FLUX.1-schnell');

        self::assertNull($c->violation(new ImageRequest()));
        self::assertNull($c->violation(new ImageRequest(1, '1792x1024')));
        self::assertNotNull($c->violation(new ImageRequest(2)));
        self::assertNotNull($c->violation(new ImageRequest(1, '512x512')));
        self::assertNotNull($c->violation(new ImageRequest(1, null, 'png')), 'no format choice on this model');
    }

    public function testFluxKleinTakesAnyMultipleOfSixteenWithinItsRange(): void
    {
        $c = (new ImageModelCatalog())->constraintsFor('black-forest-labs/FLUX.2-klein-4B');

        self::assertNull($c->violation(new ImageRequest(10, '1008x640', 'png')));
        self::assertNull($c->violation(new ImageRequest(1, '64x2048')));
        self::assertNotNull($c->violation(new ImageRequest(1, '1000x640')));
        self::assertNotNull($c->violation(new ImageRequest(1, '2064x1024')));
        self::assertNotNull($c->violation(new ImageRequest(11)));
        self::assertNotNull($c->violation(new ImageRequest(0)));
        self::assertNotNull($c->violation(new ImageRequest(1, null, 'webp')), 'webp cannot be marked, so it is not offered');
        self::assertNotNull($c->violation(new ImageRequest(1, 'large')));
    }

    public function testTheRequestFieldsCarryWhatTheModelNeeds(): void
    {
        $catalog = new ImageModelCatalog();

        self::assertSame(
            ['response_format' => 'b64_json', 'n' => 1, 'size' => '1024x1024'],
            $catalog->constraintsFor('black-forest-labs/FLUX.1-schnell')->requestParameters(new ImageRequest()),
        );
        self::assertSame(
            ['n' => 2, 'size' => '512x512', 'output_format' => 'jpeg'],
            $catalog->constraintsFor('black-forest-labs/FLUX.2-klein-4B')->requestParameters(new ImageRequest(2, '512x512', 'jpeg')),
        );
    }

    public function testWhatIsLeftIsTheSmallerOfTheTwoRemainders(): void
    {
        $month = new DateTimeImmutable('2026-09-01');

        self::assertSame(15, (new ImageBudgetStatus(20, 5, null, 0, $month))->remaining());
        self::assertSame(3, (new ImageBudgetStatus(20, 5, 100, 97, $month))->remaining());
        self::assertSame(0, (new ImageBudgetStatus(20, 25, null, 0, $month))->remaining(), 'never negative');
        self::assertSame(0, (new ImageBudgetStatus(20, 0, 10, 12, $month))->globalRemaining());
    }
}
