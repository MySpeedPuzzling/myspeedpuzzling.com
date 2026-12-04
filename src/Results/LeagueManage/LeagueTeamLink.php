<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * A stored link of an event participant to a league team (league_entrant_link) as the teams page lists it: `refused`
 * = "Not this team" (kept so that nothing derives the pair again). `ofOwnEvent` false = the participant is of an event
 * the viewer may not COMPETITION_EDIT: its name and event are never shown (masked()).
 */
readonly final class LeagueTeamLink
{
    public function __construct(
        public string $entrantId,
        public string $participantId,
        public string $participantName,
        public string $competitionName,
        public bool $refused,
        public bool $substitute,
        public string $via,
        public string $competitionId = '',
        public bool $ofOwnEvent = true,
    ) {
    }

    /**
     * The link of a participant of an event the viewer does not manage - no name, no event.
     */
    public function masked(): self
    {
        return new self($this->entrantId, $this->participantId, '', '', $this->refused, $this->substitute, $this->via, $this->competitionId, false);
    }
}
