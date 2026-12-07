<?php

declare(strict_types=1);

namespace AiConnect;

use Exception;

class UnknownPlatformException extends Exception
{
    public function __construct(
        string $message = 'Platform could not be found.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
