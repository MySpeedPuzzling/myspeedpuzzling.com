<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeaguePartKind;

/**
 * One part of a league whose sides are ranked on their own or that has a table of everybody (side-tables.md): shown
 * one at a time, chosen by `key` in the address (`?table=`). `sideId` never leaves the server.
 */
readonly final class LeaguePart
{
    public function __construct(
        public LeaguePartKind $kind,
        public string $key,
        // The side's name, or the organiser's name of the table of everybody - null = the translated default
        public null|string $name = null,
        public null|string $sideId = null,
    ) {
    }
}
