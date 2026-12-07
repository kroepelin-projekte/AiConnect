<?php

namespace AiConnect\Contract;

use AiConnect\PluginIdentity;
use AiConnect\StructuredOutput\StructuredOutputException;
use AiConnect\Usage\BudgetExceededException;
use Generator;
use Symfony\AI\Platform\Exception\ExceptionInterface;

interface AiConnectModelInterface
{
    /**
     * @throws BudgetExceededException|ExceptionInterface
     */
    public function prompt(PluginIdentity $plugin_identity, string $prompt, ?string $system_prompt = null, array $options = []): string;

    /**
     * Like prompt(), but populates and returns $output_object from the model's response instead
     * of returning free text. Pass any plain DTO instance (public properties, typed, optionally
     * with PHP doc comments describing them) - its class shape becomes a JSON schema instruction
     * for the model, and the response is deserialized back onto that same instance.
     *
     * @template T of object
     * @param T $output_object The object to populate; also returned, filled in, on success
     * @return T
     * @throws BudgetExceededException|ExceptionInterface|StructuredOutputException
     */
    public function promptForObject(PluginIdentity $plugin_identity, string $prompt, object $output_object, ?string $system_prompt = null, array $options = []): object;

    /**
     *
     * Message format (ordered):
     * - Each item must be an array with keys:
     *   - role: 'system'|'user'|'assistant'
     *   - content: non-empty string
     *
     * Example:
     * [
     *   ['role' => 'system', 'content' => 'You are a helpful assistant.'],
     *   ['role' => 'user', 'content' => 'Hello!'],
     *   ['role' => 'assistant', 'content' => 'Hi!'],
     *   ['role' => 'user', 'content' => 'Do X…'],
     * ]
     *
     * @param list<array{role: 'system'|'user'|'assistant', content: string}> $messages
     * @throws BudgetExceededException|ExceptionInterface
     */
    public function chat(PluginIdentity $plugin_identity, array $messages, array $options = []): string;

    /**
     *
     * Message format (ordered):
     * - Each item must be an array with keys:
     *   - role: 'system'|'user'|'assistant'
     *   - content: non-empty string
     *
     * Example:
     * [
     *   ['role' => 'system', 'content' => 'You are a helpful assistant.'],
     *   ['role' => 'user', 'content' => 'Hello!'],
     *   ['role' => 'assistant', 'content' => 'Hi!'],
     *   ['role' => 'user', 'content' => 'Do X…'],
     * ]
     *
     * @param list<array{role: 'system'|'user'|'assistant', content: string}> $messages
     */
    public function stream(PluginIdentity $plugin_identity, array $messages, array $options = []): Generator;

    public function addSimilaritySearchTool(): self;

    public function addTool(string $class, string $name, string $description, string $method): self;
}
