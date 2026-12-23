<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * What AddLeagueManager did (read it from the envelope's HandledStamp) - the league's settings tell who added them.
 */
enum LeagueManagerAddition: string
{
    case Added = 'added';
    // Nothing to do - manages this league already
    case AlreadyManager = 'already_manager';
    // Nothing to do - on the team the league belongs to, which may do more than a manager
    case HomeTeam = 'home_team';
    case UnknownPlayer = 'unknown_player';
    case LimitReached = 'limit_reached';
}
