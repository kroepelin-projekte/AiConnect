<?php

declare(strict_types=1);

namespace AiConnect\Tools;

use AiConnect\Mcp\arMcpServer;
use AiConnect\Mcp\McpConnection;
use AiConnect\Mcp\McpException;
use ilAiConnectPlugin;
use ilSetting;
use Mcp\Client;
use Mcp\Schema\Content\TextContent;

/**
 * One configured MCP server, as something the model can call.
 *
 * There is **one instance per server**, and that is what makes several servers possible at all:
 * `MemoryToolFactory` and `McpToolFactory` both key an object registration by `spl_object_id`, so
 * two instances are two distinct sets of tools, while registering the same *class* twice would put
 * both sets under one key and `Toolbox::getTools()` would map every one of those names to whichever
 * instance it saw last - every call to either server going to one of them, with no error anywhere.
 *
 * Two properties of this class matter more than its size suggests.
 *
 * **It connects on the first call, not on construction.** A `Tool` is built for every model, and a
 * model is built for requests that never call a tool at all. Connecting in the constructor would
 * put an MCP handshake per configured server in front of every chat message, including the ones
 * that only say hello.
 *
 * **It cannot throw.** `Toolbox::execute()` turns any exception into a `ToolExecutionException`
 * that takes the whole request down, so a server that is switched off would not cost the model one
 * tool but the user their answer. Everything here is caught and answered with a sentence the model
 * can read and act on - the same rule the built-in tools follow.
 */
final class McpTool
{
    private ?Client $client = null;

    /**
     * Set once the connection has failed, so that a model calling three tools of a server that is
     * down waits for one timeout rather than three.
     */
    private bool $unreachable = false;

    /**
     * @param list<string> $user_role_ids the roles of the person this tool answers for, used for
     *                                    the second half of the check described on `__invoke()`
     */
    public function __construct(
        private readonly arMcpServer $server,
        private readonly ilSetting $settings,
        private readonly array $user_role_ids = [],
    ) {}

    public function server(): arMcpServer
    {
        return $this->server;
    }

    /**
     * Calls a tool on this server.
     *
     * `$tool_name` is the name the *server* uses, not the one the model was told. The model never
     * sees it and never sends it: `McpArgumentResolver` reads it from the tool's metadata and puts
     * it here, which is why the two names may differ freely.
     *
     * @param array<string, mixed> $arguments
     */
    public function __invoke(string $tool_name, array $arguments = []): string
    {
        // The same check `Tool::addMcpServerTools()` already made before registering this server.
        // Making it again costs one array intersection and covers the case that registration
        // cannot: a `Model` that outlives the request it was built in. Nobody does that today, and
        // it is the same reason the built-in tools name the user id explicitly instead of trusting
        // whoever the service was built with.
        if (!$this->server->isAllowedFor($this->user_role_ids)) {
            return sprintf(
                'The tool "%s" is not available to this user. Answer without it and do not offer to '
                . 'retry.',
                $tool_name,
            );
        }

        if ($this->unreachable) {
            return sprintf(
                'The tool "%s" is currently unavailable because the server providing it cannot be reached. '
                . 'Answer without it and say that this information could not be retrieved.',
                $tool_name,
            );
        }

        try {
            $result = $this->client()->callTool($tool_name, $arguments);
        } catch (McpException $e) {
            $this->unreachable = true;

            ilAiConnectPlugin::getLogger()->warning(sprintf(
                'AiConnect: MCP server "%s" (%d) is unreachable: %s',
                $this->server->getTitle(),
                $this->server->getId(),
                $e->getMessage(),
            ));

            return sprintf(
                'The tool "%s" could not be reached: %s. Answer without it and say that this '
                . 'information could not be retrieved.',
                $tool_name,
                $e->getMessage(),
            );
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning(sprintf(
                'AiConnect: the MCP tool "%s" on server "%s" failed: %s',
                $tool_name,
                $this->server->getTitle(),
                $e->getMessage(),
            ));

            // Not marked unreachable: one tool refusing its arguments says nothing about the
            // server, and the model may well get the next call right.
            return sprintf(
                'The tool "%s" reported an error: %s. Check the arguments, or answer without it.',
                $tool_name,
                $e->getMessage(),
            );
        }

        return $this->flatten($result);
    }

    /**
     * @throws McpException
     */
    private function client(): Client
    {
        return $this->client ??= (new McpConnection($this->settings))->connect($this->server);
    }

    /**
     * The server's answer as text.
     *
     * MCP answers with a list of typed content blocks, and what goes to the model is a string -
     * whatever is not text would arrive as `[object Object]` in effect, so it is named instead of
     * dropped. An image that the model is told about by name is at least something it can mention;
     * a silently empty answer looks like a tool that works and has nothing to say.
     */
    private function flatten(\Mcp\Schema\Result\CallToolResult $result): string
    {
        $parts = [];

        foreach ($result->content as $content) {
            if ($content instanceof TextContent) {
                $parts[] = (string) $content->text;
                continue;
            }

            $parts[] = sprintf('[%s content, which cannot be passed on as text]', $content->type);
        }

        if ($result->structuredContent !== null && $result->structuredContent !== []) {
            $parts[] = json_encode(
                $result->structuredContent,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
            );
        }

        $text = trim(implode("\n\n", array_filter($parts, static fn(string $part) => trim($part) !== '')));

        if ($text === '') {
            $text = 'The tool returned no content.';
        }

        // `isError` is the tool's own way of reporting a failure it wants the model to see and
        // correct - a missing argument, a search with no results, a permission the server refused.
        // Saying so in front of the text is what turns it from an answer into a correctable
        // failure; the SDK deliberately does not raise it as an exception.
        return $result->isError ? 'The tool reported an error: ' . $text : $text;
    }
}
