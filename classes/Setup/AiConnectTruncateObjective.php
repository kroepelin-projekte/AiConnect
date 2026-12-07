<?php

namespace AiConnect\Setup;

use AiConnect\Usage\arTokenUsage;
use ilDatabaseUpdatedObjective;
use ilDBStepExecutionDBExistsObjective;
use ilDBStepReaderExistsObjective;
use ILIAS\Setup\Environment;
use ILIAS\Setup\Objective;

class AiConnectTruncateObjective implements Objective
{
    final public function getHash(): string
    {
        return hash(
            "sha256",
            self::class,
        );
    }

    final public function getLabel(): string
    {
        return 'AiConnect: Truncates usage table';
    }

    final public function isNotable(): bool
    {
        return true;
    }

    public function getPreconditions(Environment $environment): array
    {
        return [
            new ilDBStepExecutionDBExistsObjective(),
            new ilDatabaseUpdatedObjective(),
            new ilDBStepReaderExistsObjective(),
        ];
    }

    public function achieve(Environment $environment): Environment
    {
        foreach (arTokenUsage::get() as $record) {
            $record->delete();
        };

        return $environment;
    }

    public function isApplicable(Environment $environment): bool
    {
        return true;
    }
}
