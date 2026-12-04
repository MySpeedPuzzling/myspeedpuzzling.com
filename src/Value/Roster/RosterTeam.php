<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Roster;

/**
 * One ticket of a roster after the join = one team: the captain (member 1), the team's name, an optional partner, the
 * ticket's title (night + division, '' when no file had one) and its ticket number - the order number, `<order>-2`, …
 * for the further tickets of one order.
 */
readonly final class RosterTeam
{
    public function __construct(
        public int $row,
        public string $externalId,
        public string $orderNumber,
        public string $captain,
        public string $team,
        public string $partner = '',
        public string $title = '',
        public string $email = '',
        /**
         * The captain already captains an earlier ticket of the same order: one person can not play in two teams of a
         * night, so this team is left out (the organiser adds it by hand) - the first one is imported
         */
        public bool $captainRepeated = false,
    ) {
    }

    /**
     * The team's name for the league: the team question's answer, else the captain's name.
     */
    public function name(): string
    {
        return $this->team !== '' ? $this->team : $this->captain;
    }
}
