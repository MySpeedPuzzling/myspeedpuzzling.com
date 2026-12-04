<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * The closed list of the organiser's warnings on a league (CORE produces them, the organiser pages translate them).
 */
enum LeagueWarningKind: string
{
    case Unlinked = 'unlinked';
    case Conflict = 'conflict';
    case PlayedTwice = 'played_twice';
    case WrongDivision = 'wrong_division';
    case DifferentPuzzles = 'different_puzzles';
    case UnfinishedWithoutLimit = 'unfinished_without_limit';
    /** information only: a round of an event outside the league's home is kept and labelled */
    case RoundOutsideHome = 'round_outside_home';
    case RoundNotPublic = 'round_not_public';
    case TeamWithoutPeople = 'team_without_people';
    /** a member of an entry resolves to no team - an organiser note, never public */
    case PartnerNotLinked = 'partner_not_linked';
    /** an entry resolves to a removed team - left out until the team is restored */
    case RemovedTeam = 'removed_team';
    /** a stored rule no strategy takes any more - the table uses the family default (J20) */
    case UnknownRule = 'unknown_rule';
}
