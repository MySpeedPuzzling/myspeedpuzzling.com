<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;

/**
 * Who asks for a teammate, or takes it back: the rows of their account at the event, or the one of their personal link
 */
readonly final class TeammateWishAsker
{
    public function __construct(
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private CompetitionParticipantRepository $participantRepository,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationAccess $guestAccess,
    ) {
    }

    /**
     * @return list<CompetitionParticipant>
     *
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     */
    public function rows(string $competitionId, null|string $playerId, null|string $guestRegistrationId): array
    {
        if ($this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        if ($guestRegistrationId !== null) {
            $registration = $this->guestRegistrationRepository->get($guestRegistrationId);

            if ($registration->competition->id->toString() !== strtolower($competitionId)) {
                throw new GuestRegistrationNotFound();
            }

            return [$this->guestAccess->participantToChange($registration)];
        }

        return $playerId === null ? [] : array_values(array_map(
            $this->participantRepository->get(...),
            $this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId),
        ));
    }
}
