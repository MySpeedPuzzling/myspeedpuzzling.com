<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A series that is the home of a league is not deleted - the league is moved or deleted first.
 */
final class CompetitionSeriesHasLeagues extends ConflictHttpException
{
    public function __construct(
        readonly public int $leagueCount,
    ) {
        parent::__construct(sprintf('The series is the home of %d league(s) - move or delete them first.', $leagueCount));
    }
}
