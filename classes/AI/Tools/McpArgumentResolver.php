<?php

declare(strict_types=1);

namespace AiConnect\Tools;

use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolverInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\Tool as ToolDefinition;

/**
 * Passes an MCP tool call through unchanged, and leaves every other tool to the resolver that
 * already handles it.
 *
 * The default resolver works out what to pass by **reflecting on the PHP method** the tool points
 * at, and ignores the tool's declared parameters entirely (`ToolCallArgumentResolver::
 * resolveArguments()`). For the plugin's own tools that is right and is what gives them their
 * types. For a tool whose schema came from a server at runtime it is fatal in a quiet way: the
 * model sends `{"query": "..."}` for a schema that says `query`, reflection sees
 * `__invoke(string $tool_name, array $arguments)`, neither name matches, and the tool is called
 * with nothing at all - a search for the empty string rather than an error.
 *
 * So for an MCP definition the arguments are not mapped but **wrapped**: whatever the model sent
 * becomes `$arguments`, and the remote tool name comes from the definition's metadata rather than
 * from the model, which is what keeps the two name spaces apart.
 */
final class McpArgumentResolver implements ToolCallArgumentResolverInterface
{
    public function __construct(
        private readonly ToolCallArgumentResolverInterface $inner = new ToolCallArgumentResolver(),
    ) {}

    public function resolveArguments(ToolDefinition $metadata, ToolCall $toolCall): array
    {
        $remote_name = $metadata->getMetadataValue(McpToolFactory::METADATA_REMOTE_TOOL);

        if (!is_string($remote_name) || $remote_name === '') {
            return $this->inner->resolveArguments($metadata, $toolCall);
        }

        return [
            'tool_name' => $remote_name,
            'arguments' => $toolCall->getArguments(),
        ];
    }
}
