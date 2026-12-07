<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Tools\BuiltIn\ReadableDate;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * The one piece of the built-in tools that can be tested without an ILIAS.
 *
 * The three properties asserted here are the ones the tools depend on and that a rewrite could
 * quietly lose: the moment is moved into the zone it is asked for rather than printed in the
 * server's, the language decides the wording, and nothing comes back looking like a machine
 * timestamp - which is the whole reason this class exists rather than a `format()` call at each
 * call site.
 */
final class ReadableDateTest extends TestCase
{
    private const string MOMENT = '2026-09-17T12:35:00+00:00';

    public function testTheMomentIsPrintedInTheZoneItIsAskedFor(): void
    {
        $moment = new DateTimeImmutable(self::MOMENT);

        $berlin = new ReadableDate('de', new DateTimeZone('Europe/Berlin'));
        $tokyo = new ReadableDate('de', new DateTimeZone('Asia/Tokyo'));

        // 12:35 UTC is 14:35 in Berlin and 21:35 in Tokyo on this date.
        $this->assertStringContainsString('14:35', $berlin->time($moment));
        $this->assertStringContainsString('21:35', $tokyo->time($moment));
    }

    public function testTheWordingFollowsTheLanguage(): void
    {
        $moment = new DateTimeImmutable(self::MOMENT);

        $german = (new ReadableDate('de', new DateTimeZone('Europe/Berlin')))->date($moment);
        $english = (new ReadableDate('en', new DateTimeZone('Europe/Berlin')))->date($moment);

        $this->assertStringContainsString('September', $german);
        $this->assertStringContainsString('Donnerstag', $german);

        $this->assertStringContainsString('September', $english);
        $this->assertStringContainsString('Thursday', $english);
    }

    public function testADateCrossingMidnightInTheTargetZoneIsMovedWithIt(): void
    {
        // 23:30 UTC is already the next day in Berlin, and the date - not only the time - has to
        // follow. An appointment printed on the wrong day is the failure this guards against.
        $moment = new DateTimeImmutable('2026-09-17T23:30:00+00:00');

        $berlin = (new ReadableDate('en', new DateTimeZone('Europe/Berlin')))->shortDate($moment);

        $this->assertStringContainsString('18', $berlin);
    }

    public function testNothingReadsLikeAMachineTimestamp(): void
    {
        $moment = new DateTimeImmutable(self::MOMENT);
        $readable = new ReadableDate('de', new DateTimeZone('Europe/Berlin'));

        foreach ([
            $readable->dateTime($moment),
            $readable->date($moment),
            $readable->shortDateTime($moment),
            $readable->shortDate($moment),
            $readable->time($moment),
        ] as $formatted) {
            $this->assertNotSame('', $formatted);
            $this->assertStringNotContainsString('T', $formatted);
            $this->assertStringNotContainsString('2026-09-17', $formatted);
        }
    }

    public function testTheZoneIsTheOneItWasBuiltWith(): void
    {
        $zone = new DateTimeZone('Europe/Berlin');

        $this->assertSame($zone, (new ReadableDate('de', $zone))->zone());
    }
}
