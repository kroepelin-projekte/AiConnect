<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use Exception;

class BudgetExceededException extends Exception
{
    public const string PERIOD_MONTH = 'month';
    public const string PERIOD_WEEK = 'week';

    /**
     * Which of the two per-user limits refused the request.
     *
     * Consumer plugins are not required to look at it - they catch the exception and show their
     * own message, as AiConnectChat does - but a plugin that wants to say "try again on Monday"
     * rather than "try again next month" can, and the signature and default message are unchanged
     * for everything that does not.
     */
    public readonly string $period;

    public function __construct(
        string $message = 'Monthly AiConnect token budget exceeded.',
        int $code = 0,
        ?\Throwable $previous = null,
        string $period = self::PERIOD_MONTH,
    ) {
        parent::__construct($message, $code, $previous);
        $this->period = $period;
    }

    public static function monthly(): self
    {
        return new self('Monthly AiConnect token budget exceeded.', 0, null, self::PERIOD_MONTH);
    }

    public static function weekly(): self
    {
        return new self('Weekly AiConnect token budget exceeded.', 0, null, self::PERIOD_WEEK);
    }
}
