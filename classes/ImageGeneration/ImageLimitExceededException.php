<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use AiConnect\Usage\BudgetExceededException;

/**
 * A request would take the user, or the installation, past its monthly number of pictures.
 *
 * A `BudgetExceededException`, so that a consumer which already catches that one shows its budget
 * message instead of crashing; `$scope` tells the two limits apart for one that wants to say more.
 * `$period` is always the month - there is no weekly picture limit.
 */
class ImageLimitExceededException extends BudgetExceededException
{
    public const string SCOPE_USER = 'user';
    public const string SCOPE_GLOBAL = 'global';

    public readonly string $scope;

    /**
     * @param int $remaining how many pictures would still have been possible - fewer than asked for
     */
    public function __construct(string $scope, public readonly int $remaining)
    {
        parent::__construct(
            $scope === self::SCOPE_GLOBAL
                ? 'Monthly AiConnect image limit of this installation exceeded.'
                : 'Monthly AiConnect image limit exceeded.',
            0,
            null,
            self::PERIOD_MONTH,
        );
        $this->scope = $scope;
    }
}
