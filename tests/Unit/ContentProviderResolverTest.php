<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\ContentProviderResolver;
use AiConnect\DataHarvester\LoadedContent;
use AiConnect\DataHarvester\ObjectContentProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Which provider wins when more than one claims a type.
 *
 * `PluginObjectContentProvider` claims **every** repository object plugin type, by design, which
 * makes it the widest `supports()` in the list - so it is registered last and resolution has to be
 * first-match-wins. If either of those ever changed, or the registration order were reordered
 * "tidily", a future type would be swallowed by the fallback and indexed as title-and-description
 * with nothing in any log to say so.
 */
final class ContentProviderResolverTest extends TestCase
{
    public function testTheFirstProviderThatClaimsTheTypeWins(): void
    {
        $plugin_provider = $this->provider('xlsg', 'from the plugin');
        $fallback = $this->provider('xlsg', 'from the fallback');

        $resolver = new ContentProviderResolver([$plugin_provider, $fallback]);

        $this->assertSame($plugin_provider, $resolver->resolve('xlsg'));
    }

    public function testAProviderThatDoesNotClaimTheTypeIsSkipped(): void
    {
        $wrong = $this->provider('crs', 'wrong one');
        $right = $this->provider('xlsg', 'right one');

        $resolver = new ContentProviderResolver([$wrong, $right]);

        $this->assertSame($right, $resolver->resolve('xlsg'));
    }

    public function testAFallbackThatClaimsEveryPluginTypeStillLosesToASpecificOne(): void
    {
        // The realistic shape: the fallback answers true for anything beginning with "x", the way
        // ilRepositoryObjectPluginSlot::isTypePlugin() answers true for any active plugin type.
        $fallback = new class implements ObjectContentProviderInterface {
            public function supports(string $obj_type): bool
            {
                return str_starts_with($obj_type, 'x');
            }

            public function load(int $ref_id): LoadedContent
            {
                throw new \LogicException('not used in this test');
            }

            public function getSourceHash(int $ref_id): ?string
            {
                return null;
            }
        };

        $plugin_provider = $this->provider('xlsg', 'from the plugin');

        $this->assertSame(
            $plugin_provider,
            (new ContentProviderResolver([$plugin_provider, $fallback]))->resolve('xlsg'),
        );

        // …and the fallback still catches the plugin types nobody else claims.
        $this->assertSame(
            $fallback,
            (new ContentProviderResolver([$plugin_provider, $fallback]))->resolve('xoth'),
        );
    }

    private function provider(string $type, string $marker): ObjectContentProviderInterface
    {
        return new class ($type, $marker) implements ObjectContentProviderInterface {
            public function __construct(private string $type, private string $marker) {}

            public function supports(string $obj_type): bool
            {
                return $obj_type === $this->type;
            }

            public function load(int $ref_id): LoadedContent
            {
                throw new \LogicException('not used in this test: ' . $this->marker);
            }

            public function getSourceHash(int $ref_id): ?string
            {
                return $this->marker;
            }
        };
    }
}
