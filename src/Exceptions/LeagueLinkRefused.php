<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A link of an event's participant or entry to a league team that the league does not take - `reason` is one of the
 * constants; the status follows it (422 for a bad input, 409 for a conflict with the league's other teams).
 */
final class LeagueLinkRefused extends HttpException
{
    // The participant's event / the entry's round holds no round of the league (422)
    public const string NOT_IN_LEAGUE = 'not_in_league';
    // The team is removed - restore it first (422)
    public const string TEAM_REMOVED = 'team_removed';
    // The change would give a participant two linked teams in one league division (409) - `participantIds` names them
    public const string TWO_TEAMS_IN_DIVISION = 'two_teams_in_division';
    // An entry override names a week, but the entry's round is no make-up night in the league - only a make-up counts
    // for another week than its own (422)
    public const string NOT_A_MAKE_UP = 'not_a_make_up';
    // A make-up counts for an earlier week than the one its night is in, never a later one (J15) (422)
    public const string NOT_AN_EARLIER_WEEK = 'not_an_earlier_week';
    // Divisions from the event (moving-divisions.md Part 1): a person is one team for the whole league - refused while
    // somebody is linked to teams of two divisions (409) - `participantIds` names them
    public const string TEAMS_IN_SEVERAL_DIVISIONS = 'teams_in_several_divisions';

    /**
     * @param list<string> $participantIds
     */
    public function __construct(
        readonly public string $reason,
        readonly public array $participantIds = [],
    ) {
        parent::__construct(
            in_array($reason, [self::TWO_TEAMS_IN_DIVISION, self::TEAMS_IN_SEVERAL_DIVISIONS], true) ? 409 : 422,
            sprintf('The link cannot be made: %s.', $reason),
        );
    }
}
