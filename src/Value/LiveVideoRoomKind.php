<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The two video rooms a page of an online round may ask a key for (docs/features/online-competitions/contracts/
 * phase-1b.md §3, `room` of the key endpoints): the hall - the participants' puzzle cameras, the moderators, the host's
 * voice - and the studio - the host and the finishers they bring on air, watched by spectators. Which meeting that is
 * says LiveVideoScope: one hall per event day, one studio per round.
 */
enum LiveVideoRoomKind: string
{
    case Hall = 'hall';
    case Studio = 'studio';
}
