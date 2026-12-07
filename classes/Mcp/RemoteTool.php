<?php

declare(strict_types=1);

namespace AiConnect\Mcp;

/**
 * One tool of one MCP server, in the two names it has.
 *
 * `$remote_name` is what the server calls it and what goes back to it in `tools/call`.
 * `$exposed_name` is what the model is told and what comes back from the provider in a tool call.
 * They differ because two servers may both offer `search`, because a server is free to use
 * characters a provider's tool name may not contain, and because a reader of the token log should
 * be able to tell which server a call went to without looking anything up.
 *
 * `$input_schema` is the server's `inputSchema`, unchanged. That is not laziness: MCP's input
 * schema and `Symfony\AI\Platform\Tool\Tool::$parameters` are the same JSON Schema object shape -
 * `{type: 'object', properties: …, required: …}` - so translating between them could only lose
 * something.
 */
final class RemoteTool implements \JsonSerializable
{
    /**
     * The server's `inputSchema`, ready to hand to the provider.
     *
     * @var array<string, mixed>
     */
    public readonly array $input_schema;

    /**
     * @param array<string, mixed> $input_schema
     */
    public function __construct(
        public readonly string $remote_name,
        public readonly string $exposed_name,
        public readonly string $description,
        array $input_schema,
    ) {
        $this->input_schema = self::withPropertiesAsObject($input_schema);
    }

    /**
     * Keeps `properties` an empty JSON *object* rather than an empty array.
     *
     * A tool without arguments has `"properties": {}`, and the MCP SDK already turns that into a
     * `stdClass` when it reads the server's answer. The cache loses it again: `json_encode` writes
     * `{}`, `json_decode(…, true)` hands back `[]`, and `json_encode` then sends
     * `"properties": []` to the AI provider - which is not a valid JSON Schema object and is
     * rejected, taking the whole request with it rather than that one tool. Restoring the shape
     * here covers both ways a `RemoteTool` comes into being, the fresh one and the cached one.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function withPropertiesAsObject(array $schema): array
    {
        if (($schema['properties'] ?? null) === []) {
            $schema['properties'] = new \stdClass();
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $remote = isset($data['remote_name']) && is_string($data['remote_name']) ? $data['remote_name'] : '';
        $exposed = isset($data['exposed_name']) && is_string($data['exposed_name']) ? $data['exposed_name'] : '';
        $schema = isset($data['input_schema']) && is_array($data['input_schema']) ? $data['input_schema'] : [];

        // A cached entry that has lost either name cannot be called and must not be offered. It
        // would reach the provider as a tool the model can see and nothing can execute.
        if ($remote === '' || $exposed === '') {
            return null;
        }

        return new self(
            $remote,
            $exposed,
            isset($data['description']) && is_string($data['description']) ? $data['description'] : '',
            // A cached entry with no schema at all is a tool the model may call with nothing, not
            // a tool it may not call - so it gets the empty object schema rather than being
            // dropped. The constructor turns the empty `properties` into an object.
            $schema === [] ? ['type' => 'object', 'properties' => [], 'required' => []] : $schema,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'remote_name' => $this->remote_name,
            'exposed_name' => $this->exposed_name,
            'description' => $this->description,
            'input_schema' => $this->input_schema,
        ];
    }

    /**
     * The description with the administration's hint in front of it.
     *
     * In front rather than behind, because the hint is about *whether* to call the tool and the
     * server's own text about *what* it does, and a model reads a description from the start.
     */
    public function describedWith(string $hint): string
    {
        $hint = trim($hint);

        if ($hint === '') {
            return $this->description;
        }

        return $this->description === '' ? $hint : $hint . "\n\n" . $this->description;
    }
}
