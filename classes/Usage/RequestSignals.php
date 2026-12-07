<?php

declare(strict_types=1);

namespace AiConnect\Usage;

/**
 * The four things the per-request log can say that the daily rollup cannot, over a recent window.
 *
 * `arTokenUsage` aggregates a day into one row and throws away everything that makes a single
 * request interesting. `arTokenUsageLog` keeps it, and until now nothing read it. Each of these
 * numbers is a symptom with a known cause:
 *
 * - **truncated**: the model stopped because it ran out of output tokens (`finish_reason` of
 *   `length`), i.e. the user got half an answer. A few are normal; a large share means the
 *   configured maximum is too small for what people ask.
 * - **rounds per request**: 1 is a plain question. Much above 2 means the tool-calling loop is
 *   going round several times, and every round pays for the whole conversation again - this is the
 *   figure that explains a bill nobody can account for.
 * - **share with tool calls**: how often tools are used at all. Near zero with many tools
 *   registered means the model is not finding them useful and their descriptions are being paid
 *   for on every request.
 * - **thinking share**: how much of the output was reasoning the user never saw. Only models with
 *   a thinking mode report it.
 */
final readonly class RequestSignals
{
    public function __construct(
        public int $requests,
        public int $truncated,
        public int $rounds,
        public int $with_tool_calls,
        public int $tool_calls,
        public int $thinking_tokens,
        public int $output_tokens,
        public int $days,
    ) {}

    public function isEmpty(): bool
    {
        return $this->requests === 0;
    }

    public function truncatedPercent(): float
    {
        return $this->share($this->truncated, $this->requests);
    }

    public function roundsPerRequest(): float
    {
        return $this->requests > 0 ? $this->rounds / $this->requests : 0.0;
    }

    public function toolCallPercent(): float
    {
        return $this->share($this->with_tool_calls, $this->requests);
    }

    /**
     * Thinking tokens as a share of everything the models generated. Null when no model in the
     * window reported any, which is the normal case without a reasoning model - 0 % would suggest
     * a model that thinks nothing rather than one that does not report it.
     */
    public function thinkingPercent(): ?float
    {
        if ($this->thinking_tokens === 0) {
            return null;
        }

        return $this->share($this->thinking_tokens, $this->output_tokens);
    }

    private function share(int $part, int $whole): float
    {
        return $whole > 0 ? $part * 100 / $whole : 0.0;
    }
}
