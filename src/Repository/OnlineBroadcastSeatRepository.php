<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;

readonly final class OnlineBroadcastSeatRepository
{
    public const int MAX_SEATS_A_DAY = 4;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * A seat of this event that is not removed - null for anything else (another event's, a removed one, no id)
     */
    public function activeOfCompetition(string $competitionId, string $seatId): null|OnlineBroadcastSeat
    {
        if (Uuid::isValid($seatId) === false) {
            return null;
        }

        $seat = $this->entityManager->find(OnlineBroadcastSeat::class, $seatId);

        return $seat instanceof OnlineBroadcastSeat
            && $seat->competition->id->toString() === strtolower($competitionId)
            && $seat->isRemoved() === false ? $seat : null;
    }

    /**
     * The day's seats that are not removed, the oldest first
     *
     * @return list<OnlineBroadcastSeat>
     */
    public function activeOfDay(string $competitionId, DateTimeImmutable $day): array
    {
        /** @var list<OnlineBroadcastSeat> $seats */
        $seats = $this->entityManager->createQueryBuilder()
            ->select('seat')
            ->from(OnlineBroadcastSeat::class, 'seat')
            ->where('seat.competition = :competition')
            ->andWhere('seat.day = :day')
            ->andWhere('seat.removedAt IS NULL')
            ->setParameter('competition', strtolower($competitionId))
            ->setParameter('day', $day->format('Y-m-d'))
            ->orderBy('seat.createdAt')
            ->addOrderBy('seat.id')
            ->getQuery()
            ->getResult();

        return $seats;
    }

    public function ofTokenHash(string $hash): null|OnlineBroadcastSeat
    {
        $seat = $this->entityManager->getRepository(OnlineBroadcastSeat::class)->findOneBy(['tokenHash' => $hash]);

        return $seat instanceof OnlineBroadcastSeat && $seat->isRemoved() === false ? $seat : null;
    }

    public function save(OnlineBroadcastSeat $seat): void
    {
        $this->entityManager->persist($seat);
    }

    /**
     * Every seat of the event that is not removed, on any day ("Broadcast" turned off: their participants leave the halls)
     *
     * @return list<OnlineBroadcastSeat>
     */
    public function activeOf(string $competitionId): array
    {
        /** @var list<OnlineBroadcastSeat> $seats */
        $seats = $this->entityManager->createQueryBuilder()
            ->select('seat')
            ->from(OnlineBroadcastSeat::class, 'seat')
            ->where('seat.competition = :competition')
            ->andWhere('seat.removedAt IS NULL')
            ->setParameter('competition', strtolower($competitionId))
            ->orderBy('seat.createdAt')
            ->addOrderBy('seat.id')
            ->getQuery()
            ->getResult();

        return $seats;
    }
}
