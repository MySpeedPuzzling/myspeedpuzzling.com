<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * A participant of a league's event the viewer manages, as the teams page needs it: its name and event, its ticket key,
 * its MySpeedPuzzling player and its entries in the league's rounds (entry ref => its round, whether a result is entered).
 */
readonly final class LeagueLinkParticipant
{
    /**
     * @param array<string, array{roundId: string, recorded: bool}> $entries by entry ref
     */
    public function __construct(
        public string $participantId,
        public string $name,
        public string $competitionId,
        public string $competitionName,
        public null|string $ticket,
        public array $entries = [],
        public null|string $playerId = null,
        // Whether somebody else than the player vouches for the link (ParticipantLinkMethod::isConfirmed())
        public bool $confirmed = false,
    ) {
    }
}
