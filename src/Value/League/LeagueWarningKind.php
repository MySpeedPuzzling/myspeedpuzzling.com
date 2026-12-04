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
    case RoundOutsideHome = 'round_outside_home';
    case RoundNotPublic = 'round_not_public';
    case TeamWithoutPeople = 'team_without_people';
}
