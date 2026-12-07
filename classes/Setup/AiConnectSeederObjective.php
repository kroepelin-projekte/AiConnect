<?php

namespace AiConnect\Setup;

use AiConnect\Usage\arTokenUsage;
use Faker\Factory;
use ilDatabaseUpdatedObjective;
use ilDBStepExecutionDBExistsObjective;
use ilDBStepReaderExistsObjective;
use ILIAS\Setup\Environment;
use ILIAS\Setup\Objective;

class AiConnectSeederObjective implements Objective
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
        return 'AiConnect Seeder: Creates fake data for usage table.';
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
        require_once __DiR__ . '/../vendor/autoload.php';
        $faker = Factory::create();

        foreach (range(1, 500) as $i) {
            $input_tokens = $faker->numberBetween(100, 500);
            $output_tokens = $faker->numberBetween(100, 5000);

            $ar_token_usage = new arTokenUsage();
            $ar_token_usage
                ->setUserId($faker->numberBetween(1, 100))
                ->setModel($faker->randomElement(['gpt-3.5-turbo', 'gpt-4', 'text-davinci-003', 'mistral-7b-instruct']))
                ->setInputTokens($input_tokens)
                ->setOutputTokens($output_tokens)
                ->setTotalTokens($input_tokens + $output_tokens)
                ->setDate($faker->date('Y-m-d H:i:s'))
                ->setUsageType($faker->randomElement(['LLM', 'Embedding']))
                ->setPlugin($faker->randomElement(['ai-connect-chat', 'ar-connect-search']))
                ->setRequests($faker->numberBetween(1, 100))
                ->store();
        }

        return $environment;
    }

    public function isApplicable(Environment $environment): bool
    {
        return true;
    }
}
