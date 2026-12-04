<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A round the league does not take into a week (SetLeagueWeeks, AddRoundsToLeague) - `reason` is one of the constants.
 */
final class LeagueRoundRefused extends UnprocessableEntityHttpException
{
    // No such round
    public const string UNKNOWN = 'unknown';
    // Not of the league's category
    public const string CATEGORY = 'category';
    // Its event is not under the league's home (a series' editions; an organization's events and editions' series)
    public const string OUTSIDE_HOME = 'outside_home';
    // The same round for the same league division twice
    public const string DUPLICATE = 'duplicate';
    // The competition division is not one of the round's event
    public const string COMPETITION_DIVISION = 'competition_division';

    public function __construct(
        readonly public string $roundId,
        readonly public string $reason,
    ) {
        parent::__construct(sprintf('The round %s cannot be added to the league: %s.', $roundId, $reason));
    }
}
