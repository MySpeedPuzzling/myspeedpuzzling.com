<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionTeamPlace;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\Player;

readonly final class CompetitionTeamPlaceRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(CompetitionTeamPlace $place): void
    {
        $this->entityManager->persist($place);
    }

    public function delete(CompetitionTeamPlace $place): void
    {
        if ($place->askedPlayer !== null) {
            // A line in their bell nobody has read yet goes with the place
            $place->whoWasPickedMayBeTold();
        }

        $this->entityManager->remove($place);
    }

    /**
     * @return list<CompetitionTeamPlace>
     */
    public function ofRegistration(CompetitionTeamRegistration $registration): array
    {
        return $this->entityManager->getRepository(CompetitionTeamPlace::class)->findBy(['registration' => $registration]);
    }

    /**
     * @return list<CompetitionTeamPlace> one for each pair and team that wrote them down
     */
    public function ofParticipant(CompetitionParticipant $participant): array
    {
        return $this->entityManager->getRepository(CompetitionTeamPlace::class)->findBy(['participant' => $participant]);
    }

    /**
     * @param list<CompetitionParticipant> $participants
     *
     * @return list<CompetitionTeamPlace>
     */
    public function ofParticipants(array $participants): array
    {
        return $participants !== [] ? $this->entityManager->getRepository(CompetitionTeamPlace::class)->findBy(['participant' => $participants]) : [];
    }

    /**
     * @return list<CompetitionTeamPlace> written down with this account picked, taken or not
     */
    public function askedFor(Player $player): array
    {
        return $this->entityManager->getRepository(CompetitionTeamPlace::class)->findBy(['askedPlayer' => $player], ['id' => 'ASC']);
    }

    /**
     * @return list<CompetitionTeamPlace> whose person is this account now: they took the place
     */
    public function takenBy(Player $player): array
    {
        /** @var list<CompetitionTeamPlace> $places */
        $places = $this->entityManager->createQueryBuilder()
            ->select('place')
            ->from(CompetitionTeamPlace::class, 'place')
            ->innerJoin('place.participant', 'participant')
            ->where('participant.player = :playerId')
            ->andWhere('participant.deletedAt IS NULL')
            ->setParameter('playerId', $player->id->toString())
            ->orderBy('place.id')
            ->getQuery()
            ->getResult();

        return $places;
    }

    public function find(CompetitionTeamRegistration $registration, CompetitionParticipant $participant): null|CompetitionTeamPlace
    {
        return $this->entityManager->getRepository(CompetitionTeamPlace::class)->findOneBy(['registration' => $registration, 'participant' => $participant]);
    }
}
