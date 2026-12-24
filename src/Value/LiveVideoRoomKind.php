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
    // The public stage meeting of an event day (LiveVideoScope::stage()) - only LiveVideoKeys' own stage keys go there
    case Stage = 'stage';

    /**
     * The room a page's request names (`room` of the key endpoints) - never the stage meeting: a personal link or a host
     * page asking for it would get a publishing key in front of the public. Its keys come from their own endpoints only
     */
    public static function askable(string $room): null|self
    {
        $kind = self::tryFrom($room);

        return $kind === self::Stage ? null : $kind;
    }
}
