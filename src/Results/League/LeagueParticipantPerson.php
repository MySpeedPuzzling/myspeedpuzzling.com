<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\ParticipantNames\PublicNames;

/**
 * A participant of a league's public event a public league page may name under their team (GetLeagueParticipantEntrants
 * `withPeople`): the organiser's name and country and their MSP player, unmasked - LeagueReader masks them through
 * OfficialEntrantsView::entrant() like every other person on a league table.
 */
readonly final class LeagueParticipantPerson
{
    public function __construct(
        public string $name,
        public null|string $country,
        public null|string $playerId,
        public null|string $playerCode,
        public null|string $playerCountry,
        public bool $playerIsPrivate,
        // How the person's event shows names publicly (participant-names-privacy.md) and their MSP name
        public PublicNames $names,
        public null|string $playerName,
        // The event's organisers hid the name (hidden-names.md)
        public bool $isNameHidden,
    ) {
    }
}
