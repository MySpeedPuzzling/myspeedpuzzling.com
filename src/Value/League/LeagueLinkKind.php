<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * A link between a participant of a league round and a league team: `linked` = it is this team, `refused` = never derive it for this team (docs/features/leagues/README.md "Who is which team").
 */
enum LeagueLinkKind: string
{
    case Linked = 'linked';
    case Refused = 'refused';
}
