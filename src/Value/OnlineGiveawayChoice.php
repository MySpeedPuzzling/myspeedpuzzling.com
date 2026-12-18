<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a winner's prize was decided (venue-parts.md §6 "Steps" 4): `draw` - the giveaway has one prize, it is theirs
 * with the draw; `winner` - they chose it on their personal link; `host` - a host chose it for them ("told us by e-mail").
 */
enum OnlineGiveawayChoice: string
{
    case Draw = 'draw';
    case Winner = 'winner';
    case Host = 'host';
}
