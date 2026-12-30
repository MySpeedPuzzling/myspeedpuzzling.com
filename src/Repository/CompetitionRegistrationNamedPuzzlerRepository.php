<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNameDeclined;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNamedPuzzler;

/**
 * People with an account named in the answers to an organiser's own questions, and who said "This is not me"
 */
readonly final class CompetitionRegistrationNamedPuzzlerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * By the person this row of the event belongs to, on every row of theirs, one they left too
     *
     * @return list<CompetitionRegistrationNamedPuzzler>
     */
    public function ofPlayerNamedOn(string $competitionId, string $participantId, string $playerId): array
    {
        /** @var list<CompetitionRegistrationNamedPuzzler> */
        return $this->entityManager->createQueryBuilder()
            ->select('person')
            ->from(CompetitionRegistrationNamedPuzzler::class, 'person')
            ->innerJoin('person.answer', 'answer')
            ->innerJoin('answer.participant', 'participant')
            ->innerJoin(CompetitionParticipant::class, 'pressed', 'WITH', 'pressed.id = :participantId AND pressed.competition = participant.competition AND pressed.player = participant.player')
            ->where('participant.competition = :competitionId')
            ->andWhere('person.player = :playerId')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('participantId', $participantId)
            ->setParameter('playerId', $playerId)
            ->getQuery()
            ->getResult();
    }

    public function saveDeclined(CompetitionRegistrationNameDeclined $declined): void
    {
        $this->entityManager->persist($declined);
    }

    /**
     * Who does not want to be named by this account at the event
     *
     * @return list<string> player ids
     */
    public function whoDeclined(string $competitionId, string $askerId): array
    {
        /** @var list<CompetitionRegistrationNameDeclined> $declined */
        $declined = $this->entityManager->createQueryBuilder()
            ->select('declined')
            ->from(CompetitionRegistrationNameDeclined::class, 'declined')
            ->where('declined.competition = :competitionId')
            ->andWhere('declined.namedBy = :askerId')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('askerId', $askerId)
            ->getQuery()
            ->getResult();

        return array_map(static fn (CompetitionRegistrationNameDeclined $one): string => $one->player->id->toString(), $declined);
    }
}
