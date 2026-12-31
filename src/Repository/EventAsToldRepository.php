<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\EventAsTold;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Value\EventAsKnown;

readonly final class EventAsToldRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * By ids alone: the first run writes one for everybody going anywhere
     */
    public function start(string $playerId, string $competitionId, EventAsKnown $known): void
    {
        $this->entityManager->persist(new EventAsTold(
            id: Uuid::uuid7(),
            player: $this->entityManager->getReference(Player::class, Uuid::fromString($playerId)) ?? throw new LogicException('No player ' . $playerId),
            competition: $this->entityManager->getReference(Competition::class, Uuid::fromString($competitionId)) ?? throw new LogicException('No event ' . $competitionId),
            known: $known,
        ));
    }

    public function find(string $id): null|EventAsTold
    {
        return $this->entityManager->find(EventAsTold::class, $id);
    }

    /**
     * @return list<string> ids of everybody whose event is compared with what they know
     */
    public function idsInUse(): array
    {
        /** @var list<array{id: \Ramsey\Uuid\UuidInterface}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('told.id')
            ->from(EventAsTold::class, 'told')
            ->where('told.known IS NOT NULL')
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): string => $row['id']->toString(), $rows);
    }

    /**
     * @param list<string> $competitionIds
     *
     * @return list<EventAsTold>
     */
    public function ofPlayerAt(string $playerId, array $competitionIds): array
    {
        /** @var list<EventAsTold> $told */
        $told = $this->entityManager->createQueryBuilder()
            ->select('told')
            ->from(EventAsTold::class, 'told')
            ->where('told.player = :playerId')
            ->andWhere('told.competition IN (:competitionIds)')
            ->setParameter('playerId', $playerId)
            ->setParameter('competitionIds', $competitionIds)
            ->getQuery()
            ->getResult();

        return $told;
    }
}
