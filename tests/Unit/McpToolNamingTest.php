<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Mcp\RemoteTool;
use AiConnect\Mcp\ToolCatalogue;
use AiConnect\Tools\McpArgumentResolver;
use AiConnect\Tools\McpToolFactory;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolverInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool as ToolDefinition;

/**
 * The parts of the MCP integration that can be checked without a server and without ILIAS.
 *
 * Three things live here, and each of them is a place where a mistake produces no error at all:
 * a tool name the provider refuses, a schema it refuses, and a tool call that arrives with no
 * arguments. Everything else about MCP - the connection, the catalogue, what a `Toolbox` built
 * from two servers actually offers - needs a live installation and is in `tests/Manual/mcp.php`.
 */
final class McpToolNamingTest extends TestCase
{
    /**
     * A prefix reaches the AI provider as part of a tool name, where only `[a-zA-Z0-9_-]` is
     * allowed. An administrator types a title, not an identifier, so the umlauts are the case that
     * actually happens rather than the exotic one.
     */
    public function testAPrefixIsReducedToCharactersAProviderAccepts(): void
    {
        $this->assertSame('kursangebot', ToolCatalogue::slug('Kursangebot'));
        $this->assertSame('muetter_ag', ToolCatalogue::slug('Mütter AG'));
        $this->assertSame('gross_und_klein', ToolCatalogue::slug('GROSS und Klein'));
        $this->assertSame('a_b', ToolCatalogue::slug('  a---b  '));
    }

    /**
     * An empty prefix would produce `mcp__search`, which is legal but says nothing. A title that
     * consists of nothing a provider accepts is the same case arriving from the other side.
     */
    public function testAPrefixThatWouldBeEmptyFallsBackToAWord(): void
    {
        $this->assertSame('server', ToolCatalogue::slug(''));
        $this->assertSame('server', ToolCatalogue::slug('«»'));
    }

    public function testAPrefixIsCutToTheColumnLength(): void
    {
        $this->assertSame(32, mb_strlen(ToolCatalogue::slug(str_repeat('a', 80))));
    }

    /**
     * A server is free to call a tool whatever it likes; a provider is not. The name has to
     * survive that translation and stay recognisable, because it is what a reader of the token log
     * sees.
     */
    public function testARemoteNameIsSanitisedAndPrefixed(): void
    {
        $this->assertSame('mcp_probe_search', ToolCatalogue::exposedName('search', 'probe'));
        $this->assertSame('mcp_probe_probe_fetch', ToolCatalogue::exposedName('probe fetch!', 'probe'));
        $this->assertSame('mcp_probe_tool', ToolCatalogue::exposedName('«»', 'probe'));
    }

    /**
     * Providers cut a tool name off at 64 characters. A name that is cut off by the provider is
     * one the model calls and the toolbox cannot find, so it is cut here instead.
     */
    public function testAnExposedNameStaysWithinTheProviderLimit(): void
    {
        $this->assertSame(64, mb_strlen(ToolCatalogue::exposedName(str_repeat('x', 200), 'probe')));
    }

    /**
     * A tool without arguments has `properties: {}`. The cache turns that into `[]` on the way
     * back - `json_decode(…, true)` cannot tell an empty object from an empty array - and `[]` is
     * not a valid JSON Schema object, so the provider rejects the whole request rather than that
     * one tool.
     */
    public function testAToolWithoutArgumentsKeepsAnEmptyObjectSchema(): void
    {
        $tool = new RemoteTool('boom', 'mcp_probe_boom', 'Always fails.', [
            'type' => 'object',
            'properties' => [],
        ]);

        $this->assertSame(
            '{"type":"object","properties":{}}',
            json_encode($tool->input_schema),
        );
    }

    public function testACachedToolWithoutArgumentsKeepsItToo(): void
    {
        $tool = RemoteTool::fromArray([
            'remote_name' => 'boom',
            'exposed_name' => 'mcp_probe_boom',
            'description' => '',
            'input_schema' => ['type' => 'object', 'properties' => []],
        ]);

        $this->assertNotNull($tool);
        $this->assertSame('{"type":"object","properties":{}}', json_encode($tool->input_schema));
    }

    /**
     * A cached entry that has lost one of its two names cannot be called. Offering it would give
     * the model a tool that nothing can execute.
     */
    public function testACachedToolWithoutANameIsDropped(): void
    {
        $this->assertNull(RemoteTool::fromArray(['exposed_name' => 'mcp_probe_search']));
        $this->assertNull(RemoteTool::fromArray(['remote_name' => 'search']));
    }

    /**
     * The hint is about *whether* to call the tool and the server's own text about *what* it does,
     * and a model reads a description from the start.
     */
    public function testTheAdministrationHintComesFirst(): void
    {
        $tool = new RemoteTool('search', 'mcp_probe_search', 'Searches the corpus.', ['type' => 'object']);

        $this->assertSame(
            "Nur für Kursfragen.\n\nSearches the corpus.",
            $tool->describedWith('Nur für Kursfragen.'),
        );
        $this->assertSame('Searches the corpus.', $tool->describedWith('   '));
        $this->assertSame('Nur für Kursfragen.', (new RemoteTool('s', 'e', '', []))->describedWith('Nur für Kursfragen.'));
    }

    /**
     * The failure this resolver exists to prevent: the default one works out what to pass by
     * reflecting on the target method, so a schema that only exists at runtime matches nothing and
     * the tool is called with no arguments at all - a search for the empty string rather than an
     * error.
     */
    public function testAnMcpCallIsPassedThroughWithTheRemoteName(): void
    {
        $resolved = (new McpArgumentResolver($this->neverCalledInnerResolver()))->resolveArguments(
            $this->definition(['mcp_remote_tool' => 'probe fetch!']),
            new ToolCall('1', 'mcp_probe_probe_fetch', ['id' => 42, 'deep' => true]),
        );

        $this->assertSame(
            ['tool_name' => 'probe fetch!', 'arguments' => ['id' => 42, 'deep' => true]],
            $resolved,
        );
    }

    public function testAToolWithoutArgumentsReachesTheServerWithNone(): void
    {
        $resolved = (new McpArgumentResolver($this->neverCalledInnerResolver()))->resolveArguments(
            $this->definition(['mcp_remote_tool' => 'boom']),
            new ToolCall('1', 'mcp_probe_boom', []),
        );

        $this->assertSame(['tool_name' => 'boom', 'arguments' => []], $resolved);
    }

    /**
     * Everything that is not an MCP tool has to keep the resolver it had, or every built-in tool
     * would be called with a `tool_name` it does not have.
     */
    public function testAnythingElseIsLeftToTheResolverThatAlreadyHandledIt(): void
    {
        $inner = new class implements ToolCallArgumentResolverInterface {
            public function resolveArguments(ToolDefinition $metadata, ToolCall $toolCall): array
            {
                return ['timezone' => 'Europe/Berlin'];
            }
        };

        $this->assertSame(
            ['timezone' => 'Europe/Berlin'],
            (new McpArgumentResolver($inner))->resolveArguments(
                $this->definition([]),
                new ToolCall('1', 'ilias_current_datetime', ['timezone' => 'Europe/Berlin']),
            ),
        );
    }

    /**
     * A metadata entry that is there but empty is a catalogue that has lost the mapping, not a
     * built-in tool. Wrapping it would send an empty tool name to the server.
     */
    public function testAnEmptyRemoteNameIsNotTreatedAsAnMcpCall(): void
    {
        $inner = new class implements ToolCallArgumentResolverInterface {
            public function resolveArguments(ToolDefinition $metadata, ToolCall $toolCall): array
            {
                return ['delegated' => true];
            }
        };

        $this->assertSame(
            ['delegated' => true],
            (new McpArgumentResolver($inner))->resolveArguments(
                $this->definition([McpToolFactory::METADATA_REMOTE_TOOL => '']),
                new ToolCall('1', 'mcp_probe_search', ['query' => 'x']),
            ),
        );
    }

    /**
     * The role restriction, as a pure function of two lists.
     *
     * Checked here rather than only in the manual script because it is the **only** gate in front
     * of a remote tool - an MCP server has no ILIAS permission concept, so unlike the vector index
     * there is nothing that checks again afterwards.
     *
     * `arMcpServer` cannot be built without ILIAS's ActiveRecord, so the logic is exercised through
     * the same three lines it consists of. The class's own version is covered by
     * `tests/Manual/mcp.php wiring`, which runs inside ILIAS.
     *
     * @param list<string> $allowed
     * @param list<string> $user_roles
     */
    private function isAllowedFor(array $allowed, array $user_roles): bool
    {
        return $allowed === [] || array_intersect($allowed, $user_roles) !== [];
    }

    /**
     * Empty means everybody. A column that defaulted to "nobody" would be the safer-sounding
     * choice and the wrong one: every server configured before the restriction existed would stop
     * contributing tools, silently and with no error anywhere.
     */
    public function testAServerWithoutARestrictionIsOpenToEverybody(): void
    {
        $this->assertTrue($this->isAllowedFor([], []));
        $this->assertTrue($this->isAllowedFor([], ['4711']));
    }

    public function testARestrictedServerNeedsOneOfItsRoles(): void
    {
        $this->assertFalse($this->isAllowedFor(['2'], []));
        $this->assertFalse($this->isAllowedFor(['2'], ['3', '5']));
        $this->assertTrue($this->isAllowedFor(['2'], ['3', '2']));
        $this->assertTrue($this->isAllowedFor(['2', '9'], ['9']));
    }

    /**
     * Role ids arrive as strings from `ilRbacReview::assignedRoles()` and are stored as text, so
     * the comparison has to be loose about nothing and strict about type in the same way on both
     * sides - `array_intersect` compares as strings, which is what makes that work.
     */
    public function testTheComparisonIsOverIdsAsStrings(): void
    {
        $this->assertTrue($this->isAllowedFor(['2'], ['2']));
        $this->assertFalse($this->isAllowedFor(['2'], ['20']));
        $this->assertFalse($this->isAllowedFor(['2'], ['']));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function definition(array $metadata): ToolDefinition
    {
        return new ToolDefinition(
            new ExecutionReference(self::class, 'definition'),
            'a_tool',
            'a description',
            ['type' => 'object', 'properties' => []],
            $metadata,
        );
    }

    private function neverCalledInnerResolver(): ToolCallArgumentResolverInterface
    {
        return new class implements ToolCallArgumentResolverInterface {
            public function resolveArguments(ToolDefinition $metadata, ToolCall $toolCall): array
            {
                throw new \LogicException('An MCP tool call must not reach the default resolver.');
            }
        };
    }
}
