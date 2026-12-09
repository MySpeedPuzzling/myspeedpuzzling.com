<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Until when the join link offers an online round (docs/features/online-competitions/join-link.md D6, §3.4):
 * - at_start: joining closes when the round's stopwatch starts (the default)
 * - round_end: joining stays open until the round ends
 */
enum OnlineJoinCloses: string
{
    case AtStart = 'at_start';
    case RoundEnd = 'round_end';
}
