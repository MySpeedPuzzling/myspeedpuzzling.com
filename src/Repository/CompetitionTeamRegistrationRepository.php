<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\Player;

/**
 * Asked only about rounds where one person registers the whole pair or team - nowhere else is there anything to find
 */
readonly final class CompetitionTeamRegistrationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CompetitionTeamPlaceRepository $placeRepository,
    ) {
    }

    public function save(CompetitionTeamRegistration $registration): void
    {
        $this->entityManager->persist($registration);
    }

    public function delete(CompetitionTeamRegistration $registration): void
    {
        // The database deletes them too; here so that none already read is written again without its registration
        foreach ($this->placeRepository->ofRegistration($registration) as $place) {
            $this->placeRepository->delete($place);
        }

        $this->entityManager->remove($registration);
    }

    public function find(string $id): null|CompetitionTeamRegistration
    {
        return $this->entityManager->find(CompetitionTeamRegistration::class, $id);
    }

    public function ofTeam(CompetitionTeam $team): null|CompetitionTeamRegistration
    {
        return $this->entityManager->getRepository(CompetitionTeamRegistration::class)->findOneBy(['team' => $team]);
    }

    /** The one they registered in the round - with its places, or waiting */
    public function ofCaptainInRound(CompetitionParticipant $captain, CompetitionRound $round): null|CompetitionTeamRegistration
    {
        return $this->entityManager->getRepository(CompetitionTeamRegistration::class)->findOneBy(['captain' => $captain, 'round' => $round]);
    }

    /**
     * @return list<CompetitionTeamRegistration>
     */
    public function ofCaptain(CompetitionParticipant $captain): array
    {
        return $this->entityManager->getRepository(CompetitionTeamRegistration::class)->findBy(['captain' => $captain]);
    }

    /**
     * At every event
     *
     * @return list<CompetitionTeamRegistration>
     */
    public function ledBy(Player $player): array
    {
        /** @var list<CompetitionTeamRegistration> $registrations */
        $registrations = $this->entityManager->createQueryBuilder()
            ->select('registration')
            ->from(CompetitionTeamRegistration::class, 'registration')
            ->innerJoin('registration.captain', 'captain')
            ->where('captain.player = :playerId')
            ->setParameter('playerId', $player->id->toString())
            ->getQuery()
            ->getResult();

        return $registrations;
    }

    /**
     * @return list<CompetitionTeamRegistration>
     */
    public function ofRound(CompetitionRound $round): array
    {
        return $this->entityManager->getRepository(CompetitionTeamRegistration::class)->findBy(['round' => $round]);
    }
}
