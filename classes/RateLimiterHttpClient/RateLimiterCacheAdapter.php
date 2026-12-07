<?php

namespace AiConnect\RateLimiter;

use ILIAS\Cache\Container\BaseRequest;
use ILIAS\Cache\Container\Container;
use ILIAS\Cache\Services;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

class RateLimiterCacheAdapter implements StorageInterface
{
    private Container $container;

    public function __construct(Services $cache_service)
    {
        $request = new BaseRequest('rate_limiter');
        $this->container = $cache_service->get($request);
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->container->set($limiterState->getId(), serialize($limiterState));
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        global $DIC;

        $state = $this->container->get($limiterStateId, $DIC->refinery()->kindlyTo()->string());

        if (is_string($state)) {
            $limiter_state = unserialize(
                $state,
                ['allowed_classes' => ['Symfony\Component\RateLimiter\Policy\TokenBucket',]],
            );

            if ($limiter_state instanceof LimiterStateInterface) {
                return $limiter_state;
            }
        }
        return null;
    }

    public function delete(string $limiterStateId): void
    {
        $this->container->delete($limiterStateId);
    }
}
