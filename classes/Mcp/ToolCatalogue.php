<?php

declare(strict_types=1);

namespace AiConnect\Mcp;

use ilAiConnectPlugin;
use ilSetting;

/**
 * What a server offers, read from the row and refreshed on request.
 *
 * The split between `cached()` and `refresh()` is the whole point of this class and is the reason
 * MCP can be always-on at all:
 *
 * - `cached()` touches no network. It is what runs when a chat request builds its toolbox, so a
 *   message costs nothing whatever the state of the configured servers - an unreachable server
 *   contributes its last known tools, or none, and never a timeout.
 * - `refresh()` connects, asks `tools/list`, writes the result, the time and the error into the
 *   row. It runs when an administrator asks for it, and from the manual test script.
 *
 * The price is that a tool added on the server side is invisible until somebody refreshes. That is
 * stated in the administration tab next to the button, because the alternative - asking the server
 * on every message - is not a trade that a page somebody is waiting for can make.
 */
final class ToolCatalogue
{
    /**
     * Providers accept `[a-zA-Z0-9_-]` in a tool name and cut it off at 64 characters, and both
     * limits are enforced here rather than hoped for: the name reaches the provider as written, and
     * a rejected tool definition fails the whole request rather than that one tool.
     */
    private const int MAX_NAME_LENGTH = 64;

    public function __construct(
        private readonly ilSetting $settings,
    ) {}

    /**
     * The tools as this row last recorded them. Never connects, never throws.
     *
     * @return list<RemoteTool>
     */
    public function cached(arMcpServer $server): array
    {
        $json = trim($server->getCatalogueJson());

        if ($json === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            ilAiConnectPlugin::getLogger()->warning(sprintf(
                'AiConnect: the cached MCP catalogue of server %d is not readable: %s',
                $server->getId(),
                $e->getMessage(),
            ));

            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $tools = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $tool = RemoteTool::fromArray($entry);
            if ($tool !== null) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * Asks the server what it offers and records the answer on the row.
     *
     * The row is written in both outcomes. On success the catalogue is replaced and the error
     * cleared; on failure the **previous catalogue is kept** and only the error and the time are
     * written. That is deliberate: a server that is briefly unreachable should not silently take
     * its tools away from every chat until somebody notices and presses the button again.
     *
     * @return list<RemoteTool>
     *
     * @throws McpException when the server cannot be reached or answers with something unusable.
     *                      The row has already been updated when this is thrown.
     */
    public function refresh(arMcpServer $server): array
    {
        $server->setCheckedAt(time());

        try {
            $client = (new McpConnection($this->settings))->connect($server);
            $tools = $this->readAllPages($client, self::prefixOf($server));
        } catch (McpException $e) {
            $server->setLastError($e->getMessage());
            $server->update();

            throw $e;
        } catch (\Throwable $e) {
            $server->setLastError($e->getMessage());
            $server->update();

            throw new McpException(
                sprintf('The MCP server "%s" could not be read: %s', $server->getTitle(), $e->getMessage()),
                0,
                $e,
            );
        }

        $server->setLastError('');
        $server->setCatalogueJson(json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $server->update();

        return $tools;
    }

    /**
     * Every page of `tools/list`.
     *
     * A server with more tools than fit in one answer hands back a cursor, and a client that
     * ignores it sees an arbitrary prefix of the catalogue - which would look exactly like a server
     * that only has three tools. The page count is capped so that a server answering with its own
     * cursor forever cannot loop here.
     *
     * @return list<RemoteTool>
     */
    private function readAllPages(\Mcp\Client $client, string $prefix): array
    {
        $raw = [];
        $cursor = null;
        $pages = 0;

        do {
            $result = $client->listTools($cursor);

            foreach ($result->tools as $tool) {
                $raw[] = $tool;
            }

            $cursor = $result->nextCursor;
        } while ($cursor !== null && ++$pages < 20);

        return $this->name($raw, $prefix);
    }

    /**
     * Turns the server's tools into `RemoteTool`s with names the provider will accept.
     *
     * @param list<\Mcp\Schema\Tool> $raw
     *
     * @return list<RemoteTool>
     */
    private function name(array $raw, string $prefix): array
    {
        $tools = [];
        $used = [];

        foreach ($raw as $tool) {
            $exposed = $this->uniqueName($tool->name, $prefix, $used);
            $used[$exposed] = true;

            $tools[] = new RemoteTool(
                $tool->name,
                $exposed,
                trim((string) ($tool->description ?? '')),
                $tool->inputSchema,
            );
        }

        return $tools;
    }

    /**
     * @param array<string, true> $used
     */
    private function uniqueName(string $remote_name, string $prefix, array $used): string
    {
        $candidate = self::exposedName($remote_name, $prefix);

        if (!isset($used[$candidate])) {
            return $candidate;
        }

        // Two remote names that differ only in characters a provider does not allow, or only past
        // the length limit, collapse into the same candidate. A suffix is the smallest thing that
        // keeps both callable; without it the second tool would be unreachable and the first would
        // be called for both.
        for ($i = 2; $i < 100; $i++) {
            $suffix = '_' . $i;
            $shortened = mb_substr($candidate, 0, self::MAX_NAME_LENGTH - mb_strlen($suffix)) . $suffix;

            if (!isset($used[$shortened])) {
                return $shortened;
            }
        }

        return mb_substr($candidate, 0, self::MAX_NAME_LENGTH - 9) . '_' . substr(md5($remote_name), 0, 8);
    }

    /**
     * The name the model is told, from the name the server uses.
     */
    public static function exposedName(string $remote_name, string $prefix): string
    {
        $sanitised = preg_replace('/[^A-Za-z0-9_-]+/', '_', $remote_name) ?? '';
        $sanitised = trim($sanitised, '_');

        if ($sanitised === '') {
            $sanitised = 'tool';
        }

        return mb_substr('mcp_' . $prefix . '_' . $sanitised, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * The prefix a server's tool names carry: what the administrator typed, or its title when the
     * field was left empty.
     */
    public static function prefixOf(arMcpServer $server): string
    {
        return self::slug($server->getPrefix() !== '' ? $server->getPrefix() : $server->getTitle());
    }

    /**
     * A prefix an AI provider will accept in a tool name, from whatever an administrator typed.
     */
    public static function slug(string $text): string
    {
        $slug = mb_strtolower($text);
        $slug = strtr($slug, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');

        return $slug === '' ? 'server' : mb_substr($slug, 0, 32);
    }
}
