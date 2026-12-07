<?php

declare(strict_types=1);

namespace AiConnect\RateLimiter;

use Symfony\Component\RateLimiter\LimiterInterface;

final readonly class CacheFixedWindowRateLimiter
{
    public function __construct(
        private LimiterInterface $limiter,
    ) {}

    public function throttle(): void
    {
        $this->limiter->reserve(1)->wait();
    }
}
