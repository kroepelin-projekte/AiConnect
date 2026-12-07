<?php

namespace AiConnect\DataHarvester;

interface ObjectContentProviderInterface
{
    public function supports(string $obj_type): bool;

    public function load(int $ref_id): LoadedContent;
    public function getSourceHash(int $ref_id): ?string;
}
