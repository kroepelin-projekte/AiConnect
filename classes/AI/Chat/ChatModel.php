<?php

declare(strict_types=1);

namespace AiConnect\Chat;

use AiConnect\Contract\AiConnectModelInterface;
use AiConnect\NoAnswerException;
use AiConnect\PluginIdentity;
use AiConnect\StructuredOutput\StructuredOutputException;
use AiConnect\StructuredOutput\StructuredOutputRenderer;
use AiConnect\Tools\Tool;
use AiConnect\UnknownPlatformException;
use AiConnect\Usage\BudgetConfig;
use AiConnect\Usage\BudgetExceededException;
use AiConnect\Usage\TokenUsageHandler;
use AiConnect\Usage\TokenUsageTrackingPlatform;
use Exception;
use Generator;
use ilAiConnectPlugin;
use ilException;
use ILIAS\DI\Container;
use ilSetting;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Throwable;

/**
 * What a consumer plugin calls: a chat model with the budget gates, the tools and the token
 * accounting in front of it.
 *
 * Independent of the platform and of the API standard behind it - it talks to Symfony AI's
 * `PlatformInterface`, and the bridge `AiConnect\PlatformFactory` chose absorbs the difference.
 */
class ChatModel implements AiConnectModelInterface
{
    /**
     * How many rounds of the tool-calling loop one request may take.
     *
     * Symfony AI's default is 50, which is no protection at all: the message bag grows by every
     * tool result and is re-sent whole on the next round, so the *input* tokens grow with the
     * square of the round count. A question a tool cannot answer - "how many objects did I
     * create?" cannot be answered by a similarity search - makes the model rephrase and search
     * again, and 8 rounds are already six figures of input tokens (observed 2026-09-03).
     *
     * The limit scales with the number of registered tools, because a legitimate multi-tool task
     * needs at least one round per tool plus a little room to combine the results.
     */
    private const int TOOL_CALLS_PER_TOOL = 2;
    private const int MIN_TOOL_CALLS = 3;
    private const int MAX_TOOL_CALLS = 12;

    private Container $dic;
    private int $max_tokens;
    private TokenUsageHandler $token_usage_handler;
    private BudgetConfig $budget_config;
    private TokenUsageTrackingPlatform $tracking_platform;
    private Tool $tool;
    private ?Agent $agent = null;

    /**
     * @throws UnknownPlatformException
     */
    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly string $model_name,
        private readonly ilSetting $settings,
    ) {
        global $DIC;
        $this->dic = $DIC;
        $this->max_tokens = (int) $this->settings->get('max_tokens', '500');
        $this->token_usage_handler = new TokenUsageHandler();
        $this->budget_config = new BudgetConfig($this->settings);
        $this->tracking_platform = new TokenUsageTrackingPlatform($this->platform);
        $this->tool = new Tool($settings, $this->dic);
    }

    public function addSimilaritySearchTool(): self
    {
        $this->tool->addSimilaritySearchTool();
        $this->agent = null;

        return $this;
    }

    /**
     * Kept for a consumer that used to call it, and does nothing.
     *
     * MCP servers are configured in the plugin administration and registered for every model
     * (`AiConnect\Tools\Tool::addMcpServerTools()`), so there is nothing to opt into any more. It
     * no longer connects to anything and therefore no longer throws - which is the part that
     * mattered, because it used to be able to take down the request that built the model.
     *
     * @deprecated MCP servers are registered from the administration configuration.
     */
    public function addMcpTool(): self
    {
        return $this;
    }

    public function addTool(string $class, string $name, string $description, string $method): self
    {
        $this->tool->addTool($class, $name, $description, $method);
        $this->agent = null;

        return $this;
    }

    /**
     * @throws BudgetExceededException|NoAnswerException|ExceptionInterface|ilException|Exception
     */
    public function prompt(PluginIdentity $plugin_identity, string $prompt, ?string $system_prompt = null, array $options = []): string
    {
        return $this->executePrompt($plugin_identity, $prompt, $system_prompt ?? '', $options)->getContent();
    }

    /**
     * Like prompt(), but instead of freeform text, populates and returns $output_object from the
     * model's response. The object's class shape (public properties, their types and PHP doc
     * comments) is turned into a JSON schema and appended to the system prompt as an instruction,
     * and the response is deserialized back onto the same instance - so consumer plugins can pass
     * in any plain DTO class and get it filled in, instead of having to parse free text themselves.
     *
     * @throws BudgetExceededException|NoAnswerException|ExceptionInterface|StructuredOutputException|ilException|Exception
     */
    public function promptForObject(
        PluginIdentity $plugin_identity,
        string $prompt,
        object $output_object,
        ?string $system_prompt = null,
        array $options = [],
    ): object {
        $structured_output = new StructuredOutputRenderer();
        $instruction = $structured_output->buildInstruction($output_object);
        $combined_system_prompt = trim(($system_prompt ?? '') . "\n\n" . $instruction);

        $result = $this->executePrompt($plugin_identity, $prompt, $combined_system_prompt, $options);

        return $structured_output->populate($output_object, $result->getContent());
    }

    /**
     * Shared implementation behind prompt() and promptForObject(): budget checks, the actual
     * model call, and token usage recording.
     *
     * @throws BudgetExceededException|NoAnswerException|ExceptionInterface|ilException|Exception
     */
    private function executePrompt(
        PluginIdentity $plugin_identity,
        string $prompt,
        string $system_prompt,
        array $options,
    ): ResultInterface {
        $this->ensureAgentIsBuilt();

        $message_bag = new MessageBag(Message::ofUser($prompt));
        $message_bag = $message_bag->withSystemMessage(Message::forSystem($system_prompt));

        $defaults = [
            'stream' => false,
            'max_tokens' => $this->max_tokens,
            'temperature' => 0,
            'top_p' => 0.1,
            'timeout' => 180,
        ];

        /*
         * Resolve the effective options before the budget check, not after: a caller may raise
         * (or lower) max_tokens per request, and the pre-check has to reserve what this call can
         * actually consume. Checking against the configured setting instead let a call with a
         * higher max_tokens slip past a nearly exhausted budget.
         */
        $options = array_replace($defaults, $options ?? []);
        $planned_output_tokens = (int) ($options['max_tokens'] ?? $this->max_tokens);

        /*-----check monthly and weekly token budget per user-----*/
        $this->assertUserBudget(
            [
                [
                    'role' => 'system',
                    'content' => $system_prompt,
                ],
                [
                    'role' => 'user',
                    'content' => $prompt,
                ],
            ],
            $planned_output_tokens,
        );

        /*-----check global monthly token budget-----*/
        $this->assertGlobalTokenLimit();

        /*-----call model-----*/
        // callAgent() records the token usage in every case, a failure included, and translates
        // the two failures that arrive with no usable type of their own.
        return $this->callAgent($plugin_identity, $message_bag, $options);
    }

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
     * @throws BudgetExceededException|NoAnswerException|ExceptionInterface|ilException|Exception
     */
    public function chat(PluginIdentity $plugin_identity, array $messages, array $options = []): string
    {
        $this->ensureAgentIsBuilt();

        $defaults = [
            'stream' => false,
            'max_tokens' => $this->max_tokens,
            'temperature' => 0,
            'top_p' => 0.1,
            'timeout' => 180,
        ];

        $options = array_replace($defaults, $options ?? []);

        /*-----check monthly and weekly token budget per user-----*/
        // Reserve the effective max_tokens of *this* call, not the configured default - see the
        // note in executePrompt().
        $this->assertUserBudget($messages, (int) ($options['max_tokens'] ?? $this->max_tokens));

        /*-----check global monthly token budget-----*/
        $this->assertGlobalTokenLimit();

        /*-----call model-----*/
        return $this->callAgent($plugin_identity, $this->createMessageBag($messages), $options)
            ->getContent();
    }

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
     * @throws BudgetExceededException|ilException|ExceptionInterface
     */
    public function stream(PluginIdentity $plugin_identity, array $messages, array $options = []): Generator
    {
        $this->ensureAgentIsBuilt();

        $defaults = [
            'stream' => true,
            'max_tokens' => $this->max_tokens,
            'temperature' => 0,
            'top_p' => 0.1,
            'timeout' => 180,
        ];

        $options = array_replace($defaults, $options ?? []);
        // Streaming is what this method is for; a caller's 'stream' => false would bypass the
        // usage accounting below, which reads the usage from the end of the stream.
        $options['stream'] = true;

        // The same two gates as chat(), checked here and not inside the generator, so that a
        // refusal is thrown by this call and before a single header has been sent.
        $this->assertUserBudget($messages, (int) ($options['max_tokens'] ?? $this->max_tokens));
        $this->assertGlobalTokenLimit();

        $message_bag = $this->createMessageBag($messages);

        // A consumer that has already written output cannot have headers set any more, and ILIAS
        // turns PHP's warning about it into an exception that would end the request.
        if (!headers_sent()) {
            header('Content-Type: application/x-ndjson; charset=utf-8');
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
        }

        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', 'off');

        return $this->streamAndRecordUsage($plugin_identity, $message_bag, $options);
    }

    /**
     * Pass the deltas through and book the usage once the stream has ended.
     *
     * A streamed answer reports its token usage in the last chunk, so nothing is known before the
     * consumer has read the whole stream. The tracking platform collects it per round as each
     * round's stream completes; the finally books it when the stream is exhausted, when it fails,
     * and when the consumer abandons the generator. A round that was abandoned before its last
     * chunk arrived has no usage to book - the provider never sent it.
     *
     * @throws ExceptionInterface
     */
    private function streamAndRecordUsage(
        PluginIdentity $plugin_identity,
        MessageBag $message_bag,
        array $options,
    ): Generator {
        $this->tracking_platform->reset();
        $execution = $this->agent->call($message_bag, $this->toPlatformOptions($options));

        try {
            yield from $execution->getContent();
        } finally {
            $finish_reason = $execution->getMetadata()->get('finish_reason');
            $this->persistTokenUsage(
                $plugin_identity,
                null,
                $finish_reason instanceof FinishReason ? $finish_reason->getRaw() : '',
            );
        }
    }

    /**
     * The installation-wide monthly ceiling, when an administrator has switched it on.
     *
     * @throws ilException
     */
    private function assertGlobalTokenLimit(): void
    {
        if (!$this->settings->get('global_monthly_token_limit_active', '0')) {
            return;
        }

        if (!$this->token_usage_handler->isGlobalMonthlyTokenLimitReached(
            date_create_immutable(),
            (int) $this->settings->get('global_monthly_token_limit', '1000000000'),
        )) {
            throw new ilException('Monthly token limit reached. Please contact your system administrator.');
        }
    }

    /**
     * The two per-user gates in front of every model call: the monthly budget, and - when an
     * administrator has switched it on - the weekly share of it.
     *
     * Both reserve what *this* request may cost (the estimated input plus the output tokens the
     * caller asked for) rather than what it has cost so far, because the real usage is only known
     * once the model has answered. Two separate exceptions, so a consumer can tell "your month is
     * gone" from "your week is gone, try again on Monday".
     *
     * @param list<array{role?:string, content?:string}> $messages
     * @throws BudgetExceededException
     * @throws \DateMalformedStringException
     */
    private function assertUserBudget(array $messages, int $planned_output_tokens): void
    {
        $now = date_create_immutable();
        $user_id = $this->dic->user()->getId();

        if (!$this->token_usage_handler->hasMonthlyBudget(
            $now,
            $user_id,
            $this->budget_config->monthlyBudgetTokens(),
            $messages,
            $planned_output_tokens,
        )) {
            throw BudgetExceededException::monthly();
        }

        $weekly_budget_tokens = $this->budget_config->weeklyBudgetTokens();

        if ($weekly_budget_tokens === null) {
            return;
        }

        if (!$this->token_usage_handler->hasWeeklyBudget(
            $now,
            $user_id,
            $weekly_budget_tokens,
            $messages,
            $planned_output_tokens,
        )) {
            throw BudgetExceededException::weekly();
        }
    }

    private function createMessageBag(array $messages): MessageBag
    {
        $message_bag = new MessageBag();

        foreach ($messages as $i => $message) {
            if (!is_array($message) || !isset($message['role'], $message['content']) || !is_string($message['role']) || !is_string($message['content'])) {
                throw new \InvalidArgumentException(sprintf(
                    'Invalid message at index %s. Expected array{role: string, content: string}.',
                    (string) $i,
                ));
            }

            $role = $message['role'];
            $content = $message['content'];

            if (!in_array($role, ['system', 'user', 'assistant'], true)) {
                throw new \InvalidArgumentException(sprintf(
                    'Invalid role "%s" at index %s. Allowed roles: system, user, assistant.',
                    $role,
                    (string) $i,
                ));
            }

            if ($role === 'system') {
                $message_bag = $message_bag->withSystemMessage(Message::forSystem($content));
            } elseif ($role === 'user') {
                $message_bag = $message_bag->with(Message::ofUser($content));
            } else { // assistant
                $message_bag = $message_bag->with(Message::ofAssistant($content));
            }
        }

        return $message_bag;
    }

    /**
     * Persists the per-request detail (rounds, tool calls, reasoning tokens, finish reason) that
     * arTokenUsage's daily rollup throws away, and leaves the same as a debug breadcrumb so it
     * can be tailed live without a DB query.
     */
    private function recordTokenUsage(
        PluginIdentity $plugin_identity,
        TokenUsageInterface $token_usage,
        string $finish_reason,
    ): void {
        $round_count = $this->tracking_platform->getRoundCount();
        $tool_call_count = $this->tracking_platform->getToolCallCount();
        $thinking_tokens = $token_usage->getThinkingTokens() ?? 0;
        $tool_tokens = $token_usage->getToolTokens() ?? 0;

        ilAiConnectPlugin::getLogger()->debug(sprintf(
            'Token usage: model=%s rounds=%d tool_calls=%d prompt=%s completion=%s thinking=%s tool_tokens=%s total=%s finish_reason=%s',
            $this->model_name,
            $round_count,
            $tool_call_count,
            $token_usage->getPromptTokens() ?? 'n/a',
            $token_usage->getCompletionTokens() ?? 'n/a',
            $thinking_tokens,
            $tool_tokens,
            $token_usage->getTotalTokens() ?? 'n/a',
            $finish_reason !== '' ? $finish_reason : 'n/a',
        ));

        $this->token_usage_handler->logRequestDetail(
            date_create_immutable(),
            $plugin_identity,
            $this->model_name,
            $this->dic->user()->getId(),
            $token_usage->getPromptTokens() ?? 0,
            $token_usage->getCompletionTokens() ?? 0,
            $thinking_tokens,
            $tool_tokens,
            $token_usage->getTotalTokens() ?? 0,
            $round_count,
            $tool_call_count,
            $finish_reason,
        );
    }

    private function ensureAgentIsBuilt(): void
    {
        if ($this->agent !== null) {
            return;
        }

        $toolbox = $this->tool->getToolBox();

        // Since Symfony AI 1.0 the agent drives the tool loop itself, and the tool messages of that
        // loop never reach the caller's MessageBag - what `excludeToolMessages: true` used to ask for.
        $this->agent = new Agent(
            $this->tracking_platform,
            $this->model_name,
            toolbox: $toolbox,
            maxToolCalls: $this->maxToolCalls($toolbox),
        );
    }

    /**
     * The round limit for this agent, derived from how many tools it actually has.
     *
     * Falls back to one tool's worth if the toolbox cannot be inspected: a limit that is a little
     * off is better than a request that runs until the provider gives up.
     */
    private function maxToolCalls(ToolboxInterface $toolbox): int
    {
        try {
            $tool_count = count($toolbox->getTools());
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning(
                'Could not count tools, falling back to the minimum round limit: ' . $e->getMessage(),
            );
            $tool_count = 1;
        }

        return max(
            self::MIN_TOOL_CALLS,
            min(self::MAX_TOOL_CALLS, $tool_count * self::TOOL_CALLS_PER_TOOL + 1),
        );
    }

    /**
     * Run one request through the agent and account for what it spent, whatever the outcome.
     *
     * Three things happen here that did not happen when both callers had their own copy of this:
     *
     * - **The tokens are recorded even when the call throws.** A tool-calling loop that fails on
     *   its eighth round has spent seven rounds' worth of tokens, and before this they were
     *   invisible to both the monthly budget and the usage table.
     * - **A runaway loop says so.** MaxIterationsExceededException is the round limit above doing
     *   its job; passing it on as-is leaves the caller with a message about "iterations" that no
     *   author can act on.
     * - **A truncated answer says so.** When a model spends its whole allowance before writing
     *   anything, the API answers `finish_reason: "length"` with `content: null`. Symfony AI 1.0
     *   turns that into an empty TextResult, which would reach the caller as an empty string and
     *   look like an answer; it means "raise max_tokens" (see assertAnswered()). A model cut off
     *   inside a tool call is the same situation and arrives as Symfony's MaxOutputTokensException.
     *   An answer that was cut off after it had begun is returned as it is, as before.
     *
     * @throws NoAnswerException
     */
    private function callAgent(
        PluginIdentity $plugin_identity,
        MessageBag $message_bag,
        array $options,
    ): ResultInterface {
        $this->tracking_platform->reset();

        $result = null;
        // The finish reason to book when there is no result to read it from.
        $failed_finish_reason = null;

        try {
            /*
             * Since Symfony AI 1.0 call() returns a lazy Execution that runs only when it is read.
             * getResult() drives it to the end here, inside the try: otherwise the exceptions below
             * would surface in the caller's getContent(), and the finally would book the usage of a
             * request that had not started yet - which is none.
             */
            $result = $this->agent->call($message_bag, $this->toPlatformOptions($options))->getResult();

            // After the assignment, so that the finally books the request with its finish_reason.
            $this->assertAnswered($result);

            return $result;
        } catch (MaxIterationsExceededException $e) {
            throw new NoAnswerException(
                NoAnswerException::REASON_TOOL_LOOP,
                'The model kept calling tools without arriving at an answer and was stopped after '
                . $this->maxToolCalls($this->tool->getToolBox()) . ' rounds. Nothing was returned. '
                . 'This usually means the question cannot be answered by the tools it has - a '
                . 'similarity search cannot count, list or answer questions about metadata. '
                . 'Sharpening the similarity search prompt is the usual fix.',
                0,
                $e,
            );
        } catch (MaxOutputTokensException $e) {
            $failed_finish_reason = 'length';

            throw new NoAnswerException(
                NoAnswerException::REASON_TRUNCATED,
                'The model used up max_tokens in the middle of a tool call, so there is no answer. '
                . 'Nothing was changed. Raising max_tokens for this call fixes it.',
                0,
                $e,
            );
        } finally {
            $this->persistTokenUsage($plugin_identity, $result, $failed_finish_reason);
        }
    }

    /**
     * Refuse a result that is empty because the model ran out of max_tokens before it began.
     *
     * Only that combination: an empty answer the model chose to give ends with "stop" and is
     * passed on, and a long answer cut off at the limit has content and is passed on too. The
     * finish reason is compared by its normalised case, so that it does not depend on how the
     * API standard spells it.
     *
     * @throws NoAnswerException
     */
    private function assertAnswered(ResultInterface $result): void
    {
        $finish_reason = $result->getMetadata()->get('finish_reason');
        if (!$finish_reason instanceof FinishReason || !$finish_reason->is(FinishReasonCase::LENGTH)) {
            return;
        }

        $content = $result->getContent();
        if (!is_string($content) || trim($content) !== '') {
            return;
        }

        throw new NoAnswerException(
            NoAnswerException::REASON_TRUNCATED,
            'The model stopped before it had written anything: it used up max_tokens while '
            . 'still reasoning, so the answer came back empty (finish_reason "length" with no '
            . 'content). Nothing was changed. Raising max_tokens for this call fixes it.',
        );
    }

    /**
     * `max_tokens` is this plugin's own option name - consumers pass it and the budget gate reads
     * it - but it is the OpenAI spelling. Symfony AI's canonical PlatformOptions::MAX_OUTPUT_TOKENS
     * is translated by every bridge into its own field, so handing that over keeps the model call
     * independent of the API standard behind it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function toPlatformOptions(array $options): array
    {
        if (array_key_exists('max_tokens', $options)) {
            $options[PlatformOptions::MAX_OUTPUT_TOKENS] = $options['max_tokens'];
            unset($options['max_tokens']);
        }

        return $options;
    }

    /**
     * Write down what the rounds so far consumed. Never throws: accounting must not turn a failed
     * request into a different failure, and must not hide the original one.
     */
    private function persistTokenUsage(
        PluginIdentity $plugin_identity,
        ?ResultInterface $result,
        ?string $failed_finish_reason = null,
    ): void {
        try {
            /*
             * Usage comes from the tracking platform, not from the result's own metadata: with
             * tools involved the loop makes several API calls and the result carries only the last
             * one's numbers. The tracking platform sums all of them - which is also why this works
             * for a request that never produced a result at all.
             */
            $token_usage = $this->tracking_platform->getAggregatedUsage();
            if (!$token_usage instanceof TokenUsageInterface && $result !== null) {
                $token_usage = $result->getMetadata()->get('token_usage');
            }

            if (!$token_usage instanceof TokenUsageInterface) {
                // Not a single round completed, so nothing was spent.
                return;
            }

            // A request that failed for a known reason - a tool call cut off at max_tokens - still
            // gets its detail row, so that the truncation shows up in the request signals.
            if ($result !== null) {
                $finish_reason = $result->getMetadata()->get('finish_reason')?->getRaw() ?? '';
                $this->recordTokenUsage($plugin_identity, $token_usage, $finish_reason);
            } elseif ($failed_finish_reason !== null) {
                $this->recordTokenUsage($plugin_identity, $token_usage, $failed_finish_reason);
            }

            $this->token_usage_handler->saveTokenUsage(
                date_create_immutable(),
                $plugin_identity,
                $this->model_name,
                $this->dic->user()->getId(),
                $token_usage->getPromptTokens(),
                $token_usage->getCompletionTokens(),
                $token_usage->getTotalTokens(),
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->error('Could not record token usage: ' . $e->getMessage());
        }
    }
}
