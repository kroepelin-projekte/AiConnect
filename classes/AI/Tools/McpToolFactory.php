<?php

declare(strict_types=1);

namespace AiConnect\Tools;

use AiConnect\Mcp\RemoteTool;
use Symfony\AI\Agent\Toolbox\Exception\ToolException;
use Symfony\AI\Agent\Toolbox\ToolFactoryInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool as ToolDefinition;

/**
 * Turns a server's catalogue into tool definitions the provider understands.
 *
 * `MemoryToolFactory` cannot do this, and the reason is worth stating because it looks at first as
 * though it could: it builds a tool's parameters with `JsonSchema\Factory::buildParameters()`, by
 * **reflecting on a PHP method**. A tool whose arguments are only known at runtime - which is every
 * tool on every MCP server - has no PHP method to reflect. This factory hands the server's own
 * `inputSchema` through instead, which is possible because MCP's input schema and
 * `Symfony\AI\Platform\Tool\Tool::$parameters` are the same JSON Schema object shape.
 *
 * The other half of that trade is `McpArgumentResolver`: the default resolver reflects on the same
 * method to work out what to pass, so a schema it has never seen would arrive as no arguments at
 * all. The two classes only make sense together.
 *
 * ## The metadata entry is load-bearing
 *
 * Every definition carries `METADATA_REMOTE_TOOL` - the name the *server* uses. It is the only
 * place that mapping exists: the provider sends back the name the model was told, the resolver
 * looks the remote name up here, and `McpTool` sends that. Drop it and every call goes out under
 * a name the server has never heard of.
 */
final class McpToolFactory implements ToolFactoryInterface
{
    public const string METADATA_REMOTE_TOOL = 'mcp_remote_tool';
    public const string METADATA_SERVER_ID = 'mcp_server_id';

    /**
     * Keyed by `spl_object_id` of the `McpTool`, exactly as `MemoryToolFactory` keys its objects -
     * per instance, because one instance is one server.
     *
     * @var array<int, list<ToolDefinition>>
     */
    private array $definitions = [];

    /**
     * @param list<RemoteTool> $tools
     */
    public function register(McpTool $tool, array $tools): void
    {
        $server = $tool->server();
        $hint = $server->getHint();
        $definitions = [];

        foreach ($tools as $remote) {
            $definitions[] = new ToolDefinition(
                new ExecutionReference(McpTool::class, '__invoke'),
                $remote->exposed_name,
                $remote->describedWith($hint),
                $remote->input_schema,
                [
                    self::METADATA_REMOTE_TOOL => $remote->remote_name,
                    self::METADATA_SERVER_ID => $server->getId(),
                ],
            );
        }

        if ($definitions === []) {
            return;
        }

        $this->definitions[spl_object_id($tool)] = $definitions;
    }

    public function isEmpty(): bool
    {
        return $this->definitions === [];
    }

    public function getTool(object|string $reference): iterable
    {
        // A class-string reference cannot be answered here even when it is `McpTool::class`: the
        // whole point of the per-instance keying is that the class alone does not say which server
        // is meant. Throwing lets `ChainFactory` move on to the next factory.
        if (!is_object($reference)) {
            throw ToolException::invalidReference($reference);
        }

        $key = spl_object_id($reference);

        if (!isset($this->definitions[$key])) {
            throw ToolException::invalidReference($reference::class);
        }

        yield from $this->definitions[$key];
    }
}
