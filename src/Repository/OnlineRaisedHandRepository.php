<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineRaisedHand;

readonly final class OnlineRaisedHandRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function of(string $scope, string $participantId): null|OnlineRaisedHand
    {
        return $this->entityManager->getRepository(OnlineRaisedHand::class)->findOneBy([
            'scope' => strtolower($scope),
            'participant' => strtolower($participantId),
        ]);
    }

    /**
     * The hands of a lounge in line - the first raised first
     *
     * @return list<OnlineRaisedHand>
     */
    public function inLine(string $scope): array
    {
        /** @var list<OnlineRaisedHand> $hands */
        $hands = $this->entityManager->createQueryBuilder()
            ->select('hand')
            ->from(OnlineRaisedHand::class, 'hand')
            ->where('hand.scope = :scope')
            ->orderBy('hand.raisedAt')
            ->addOrderBy('hand.id')
            ->setParameter('scope', strtolower($scope))
            ->getQuery()
            ->getResult();

        return $hands;
    }

    /**
     * Every hand of these participants in the event's lounges - a person taken out
     *
     * @param list<string> $participantIds
     * @return list<OnlineRaisedHand>
     */
    public function ofParticipants(string $competitionId, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineRaisedHand> $hands */
        $hands = $this->entityManager->createQueryBuilder()
            ->select('hand')
            ->from(OnlineRaisedHand::class, 'hand')
            ->where('hand.competition = :competitionId')
            ->andWhere('hand.participant IN (:participantIds)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $hands;
    }

    public function save(OnlineRaisedHand $hand): void
    {
        $this->entityManager->persist($hand);
    }

    public function delete(OnlineRaisedHand $hand): void
    {
        $this->entityManager->remove($hand);
    }
}
