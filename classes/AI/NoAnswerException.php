<?php

declare(strict_types=1);

namespace AiConnect;

use Exception;
use Throwable;

/**
 * The model was reached, was paid for, and still returned no answer.
 *
 * Two situations produce it, and both used to arrive at the caller as something else entirely:
 *
 * - {@see self::REASON_TRUNCATED}: the model used up `max_tokens` before it wrote anything, so the
 *   API answered `finish_reason: "length"` with `content: null`. Symfony AI 1.0 turns that into
 *   an empty answer, which a caller would take for one; before 1.0 it was a `TypeError` out of a
 *   vendor directory. A model cut off inside a tool call (Symfony's `MaxOutputTokensException`)
 *   is reported the same way.
 * - {@see self::REASON_TOOL_LOOP}: the model kept calling tools without arriving at an answer and
 *   hit the round limit. Symfony AI's `MaxIterationsExceededException` says "maximum number of
 *   tool calling iterations exceeded", which tells an author nothing they can act on.
 *
 * Consumers should catch this and show `getMessage()`; `getReason()` is there for the ones that
 * want to distinguish the two without matching on text. Anything else that goes wrong stays the
 * exception it was.
 */
class NoAnswerException extends Exception
{
    /** The answer was cut off before it began - raise `max_tokens`. */
    public const string REASON_TRUNCATED = 'truncated';

    /** The tool-calling loop ran out of rounds - the question is not one the tools can answer. */
    public const string REASON_TOOL_LOOP = 'tool_loop';

    public function __construct(
        private readonly string $reason,
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
