<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Value\League\LeaguePartnerLeftOut;

/**
 * Somebody in a pair/team that counts for a league team through its other people, linked to no team - one per person
 * and team however many nights they played (a person has a participant per event, matched by name within the team).
 */
readonly final class LeagueUnlinkedPartner
{
    /**
     * @param non-empty-list<string> $participantIds lower case
     * @param string $name empty for a person of an event the viewer does not manage
     * @param null|LeaguePartnerLeftOut $leftOut null = belongs clearly to the team
     * @param list<string> $otherEntrantIds the other teams they played with (two_teams)
     */
    public function __construct(
        public string $entrantId,
        public array $participantIds,
        public string $name,
        public null|LeaguePartnerLeftOut $leftOut = null,
        public array $otherEntrantIds = [],
    ) {
    }

    /**
     * Whether the organiser may link them one by one: everybody of their events but a refused pair (it has its "Link
     * again") and somebody of two teams (their results count for the team they played with already).
     */
    public function canBeLinked(): bool
    {
        return $this->leftOut === null || $this->leftOut === LeaguePartnerLeftOut::PairFull;
    }
}
