<?php

namespace AiConnect\Setup;

use ilDatabaseUpdateStepsExecutedObjective;
use ilDatabaseUpdateStepsMetricsCollectedObjective;
use ILIAS\Setup\Agent\NullAgent;
use ILIAS\Setup\Metrics\Storage;
use ILIAS\Setup\Objective;
use ILIAS\Setup\ObjectiveConstructor;
use ILIAS\Setup\Config;

class SetupAgent extends NullAgent
{
    public function getBuildObjective(): Objective
    {
        return new ilDatabaseUpdateStepsExecutedObjective(new DatabaseUpdateSteps());
    }

    public function getStatusObjective(Storage $storage): Objective
    {
        return new ilDatabaseUpdateStepsMetricsCollectedObjective($storage, new DatabaseUpdateSteps());
    }

    public function getNamedObjectives(?Config $config = null): array
    {
        return [
            'usage_table_seeder' => new ObjectiveConstructor(
                'Creates Date for usage table.',
                function () {
                    return new AiConnectSeederObjective();
                },
            ),
            'truncate_usage_table' => new ObjectiveConstructor(
                'Truncates usage table.',
                function () {
                    return new AiConnectTruncateObjective();
                },
            ),
        ];
    }
}
