<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum RoundCategory: string
{
    case Solo = 'solo';
    case Duo = 'duo';
    case Team = 'team';

    /**
     * How many people a pair or team is expected to have: 2 in a pair round, the organiser's setting in a team round (null =
     * not set), null in a solo round
     */
    public function expectedTeamSize(null|int $teamSize): null|int
    {
        return match ($this) {
            self::Solo => null,
            self::Duo => 2,
            self::Team => $teamSize,
        };
    }
}
