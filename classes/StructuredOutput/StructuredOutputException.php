<?php

declare(strict_types=1);

namespace AiConnect\StructuredOutput;

use Exception;

class StructuredOutputException extends Exception
{
    public function __construct(
        string $message = 'The AI response could not be parsed into the requested object.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
