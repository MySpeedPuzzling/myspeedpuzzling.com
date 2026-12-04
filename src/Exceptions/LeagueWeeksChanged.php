<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Somebody changed the league's weeks since they were read (SetLeagueWeeks `expectedVersion`) - read them again.
 */
final class LeagueWeeksChanged extends ConflictHttpException
{
    public function __construct(
        readonly public string $currentVersion,
    ) {
        parent::__construct('The weeks changed meanwhile - reload them and try again.');
    }
}
