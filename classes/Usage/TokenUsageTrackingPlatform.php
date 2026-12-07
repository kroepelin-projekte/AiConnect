<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Decorates a platform to record the token usage - and tool calls - of every underlying API
 * call it makes.
 *
 * Symfony AI's Agent only exposes the token_usage of the *last* API call as metadata on the
 * result it returns. That is correct for a plain prompt (one call, one result), but wrong as
 * soon as a tool-calling loop runs: each round (deciding to call a tool, calling it again with
 * the tool result, ...) is a separate API call with its own prompt/completion/reasoning tokens,
 * and only the final round's numbers survive on the result Model.php reads. The number of tool
 * calls actually executed isn't exposed at all.
 *
 * Every such call goes through PlatformInterface::invoke() exactly once, no matter how many
 * rounds a tool-calling loop needs - so hooking in here, instead of trying to track nesting
 * through the agent's input/output processors, is the one place all of them are guaranteed to
 * pass through.
 *
 * Usage: call reset() before a logical request (Model::prompt()/chat()), then read the getters
 * below after $agent->call() returns to get the true totals across every round.
 */
final class TokenUsageTrackingPlatform implements PlatformInterface
{
    /**
     * @var TokenUsageInterface[]
     */
    private array $usages = [];

    private int $tool_call_count = 0;

    public function __construct(
        private readonly PlatformInterface $platform,
    ) {}

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $deferred_result = $this->platform->invoke($model, $input, $options);

        /*
         * A round whose conversion fails never reaches onConvert(), although the provider may have
         * answered - and billed - it in full. The case that matters: a model that runs out of
         * max_tokens inside a tool call, which the generic bridge turns into a
         * MaxOutputTokensException while converting. The usage is in the raw response all the
         * same, so it is read from there. Best effort: an error body without usage, or one the
         * extractor cannot read, simply adds nothing - and must never replace the original
         * exception with one from here.
         */
        $deferred_result->onError(function () use ($deferred_result, $options): void {
            try {
                $usage = $deferred_result->getResultConverter()->getTokenUsageExtractor()
                    ?->extract($deferred_result->getRawResult(), $options);
                if ($usage instanceof TokenUsageInterface) {
                    $this->usages[] = $usage;
                }
            } catch (\Throwable) {
                // Nothing to record.
            }
        });

        $deferred_result->onConvert(function (ResultInterface $result): ResultInterface {
            $usage = $result->getMetadata()->get('token_usage');
            if ($usage instanceof TokenUsageInterface) {
                $this->usages[] = $usage;
            }

            $this->tool_call_count += count($this->extractToolCalls($result));

            return $result;
        });

        return $deferred_result;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    /**
     * Clears the recorded calls. Call before starting a new logical request.
     */
    public function reset(): void
    {
        $this->usages = [];
        $this->tool_call_count = 0;
    }

    /**
     * Number of API calls recorded since the last reset() - i.e. 1 for a plain prompt, >1 as
     * soon as a tool-calling loop needed extra rounds. Mainly useful for debugging/verifying
     * that the aggregation actually kicked in.
     */
    public function getRoundCount(): int
    {
        return count($this->usages);
    }

    /**
     * Sums the token usage of every API call recorded since the last reset(), i.e. across every
     * round of a tool-calling loop - not just the one the agent happens to return.
     */
    public function getAggregatedUsage(): ?TokenUsageInterface
    {
        return [] === $this->usages ? null : new TokenUsageAggregation($this->usages);
    }

    /**
     * Number of individual tool calls the model actually requested since the last reset() -
     * a single round can already contain several (a model may ask for multiple tools at once).
     */
    public function getToolCallCount(): int
    {
        return $this->tool_call_count;
    }

    /**
     * @return \Symfony\AI\Platform\Result\ToolCall[]
     */
    private function extractToolCalls(ResultInterface $result): array
    {
        if ($result instanceof ToolCallResult) {
            return $result->getContent();
        }

        if ($result instanceof MultiPartResult) {
            return $result->asToolCallResult()?->getContent() ?? [];
        }

        return [];
    }
}
