<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\ParticipantSource;

/**
 * Whether the personal link of a registration without an account still manages it (docs/features/competitions-management/
 * registration.md "Without an account"): not once the organiser removed it or an account took it over. A row that holds a
 * result or became one of the organiser's own list is changed by the organiser.
 */
readonly final class GuestRegistrationAccess
{
    public function __construct(
        private OfficialResultsGuard $officialResultsGuard,
    ) {
    }

    /**
     * @throws GuestRegistrationRefused
     */
    public function participantToChange(GuestRegistration $registration): CompetitionParticipant
    {
        $participant = $registration->participant;

        if ($participant === null || $participant->isDeleted() || $participant->player !== null) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::NotYours);
        }

        if ($this->isTheOrganisers($participant)) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::AskOrganiser);
        }

        return $participant;
    }

    public function isTheOrganisers(CompetitionParticipant $participant): bool
    {
        return $participant->source !== ParticipantSource::SelfJoined
            || $this->officialResultsGuard->participantHasOfficialData($participant->id->toString());
    }
}
