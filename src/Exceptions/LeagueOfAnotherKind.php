<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\League\LeagueKind;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A change of a season sent to a ranking over time, or the other way round (LeagueKindGuard).
 */
final class LeagueOfAnotherKind extends ConflictHttpException
{
    public function __construct(
        readonly public LeagueKind $kind,
    ) {
        parent::__construct($kind === LeagueKind::Rolling
            ? 'This league is a ranking over time - it has no weeks, teams, divisions or sides.'
            : 'This league is a season, not a ranking over time.');
    }
}
