<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\MembershipDay;

readonly final class MembershipDayRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(MembershipDay $membershipDay): void
    {
        $this->entityManager->persist($membershipDay);
    }

    /**
     * The players already recorded for the day
     *
     * @return array<string, true> player id => true
     */
    public function recordedPlayerIds(DateTimeImmutable $day): array
    {
        /** @var list<array{playerId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(membership_day.player) AS playerId')
            ->from(MembershipDay::class, 'membership_day')
            ->where('membership_day.day = :day')
            ->setParameter('day', $day->format('Y-m-d'))
            ->getQuery()
            ->getArrayResult();

        $ids = [];

        foreach ($rows as $row) {
            $ids[(string) $row['playerId']] = true;
        }

        return $ids;
    }
}
