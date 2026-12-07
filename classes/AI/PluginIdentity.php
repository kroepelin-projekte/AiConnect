<?php

declare(strict_types=1);

namespace AiConnect;

final readonly class PluginIdentity
{
    public function __construct(
        public string $name,
    ) {}
}
