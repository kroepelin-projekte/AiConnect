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
     * Like chat(), but returns the answer piece by piece while it is generated, for an interface
     * that shows the text as it is written. Checks the same budgets as chat().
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
     * @return Generator<\Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface> The answer as it
     *         arrives; a TextDelta carries the visible text. The generator has to be read to the
     *         end: the token usage is booked when the stream is finished, because the platform
     *         reports it only in the last chunk.
     * @throws BudgetExceededException|ExceptionInterface
     */
    public function stream(PluginIdentity $plugin_identity, array $messages, array $options = []): Generator;

    /**
     * Lets the model search the vector index for content the asking user may read. Access is
     * checked per hit and per request; nothing the user cannot open reaches the model.
     *
     * The tool's description, which tells the model when to search, is the "Similarity Search
     * Prompt" of the plugin configuration. Does nothing while the vector store is switched off.
     */
    public function addSimilaritySearchTool(): self;

    /**
     * Registers a method of your own plugin as a tool the model may call.
     *
     * @param class-string $class  The class whose method is called. It is instantiated with
     *                             `new $class()`, so its constructor may not require arguments.
     *                             The method's parameters, with their types and doc comments,
     *                             become the arguments the model has to provide.
     * @param string $name         The tool's name as the model sees it, unique per model.
     * @param string $description  When and what for the model should call it. The model decides
     *                             from this text alone, so say it plainly.
     * @param string $method       The public method to call; its return value is handed back to
     *                             the model. It should not throw - an exception ends the whole
     *                             request, a returned sentence lets the model react.
     */
    public function addTool(string $class, string $name, string $description, string $method): self;
}
