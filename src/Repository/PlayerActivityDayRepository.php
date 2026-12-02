<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\PlayerActivityDay;
use SpeedPuzzling\Web\Value\Platform;

readonly final class PlayerActivityDayRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Raw upsert instead of persist(): the (player, day) row usually already
     * exists - the upsert keeps the hot path a single statement and guarantees
     * one-row-per-day even when the Redis dedup marker is gone. A conflict only
     * turns this platform's flag on (a player may use several platforms a day);
     * when the flag is already on, the WHERE leaves the row untouched instead of
     * writing a new row version. Day boundaries are UTC.
     */
    public function recordActivity(UuidInterface $playerId, DateTimeImmutable $now, Platform $platform): void
    {
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));

        // From the enum, never from input - safe to put into the statement
        $flag = match ($platform) {
            Platform::Web => 'seen_web',
            Platform::Ios => 'seen_ios',
            Platform::Android => 'seen_android',
        };

        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO player_activity_day (id, player_id, day, first_seen_at, seen_web, seen_ios, seen_android)
             VALUES (:id, :playerId, :day, :firstSeenAt, :seenWeb, :seenIos, :seenAndroid)
             ON CONFLICT (player_id, day) DO UPDATE SET {$flag} = true
             WHERE player_activity_day.{$flag} = false",
            [
                'id' => Uuid::uuid7()->toString(),
                'playerId' => $playerId->toString(),
                'day' => $utcNow->format('Y-m-d'),
                'firstSeenAt' => $utcNow->format('Y-m-d H:i:sP'),
                'seenWeb' => $platform === Platform::Web,
                'seenIos' => $platform === Platform::Ios,
                'seenAndroid' => $platform === Platform::Android,
            ],
            [
                'seenWeb' => ParameterType::BOOLEAN,
                'seenIos' => ParameterType::BOOLEAN,
                'seenAndroid' => ParameterType::BOOLEAN,
            ],
        );
    }

    public function deleteOlderThan(DateTimeImmutable $before): int
    {
        return $this->entityManager->createQueryBuilder()
            ->delete(PlayerActivityDay::class, 'a')
            ->where('a.day < :before')
            ->setParameter('before', $before->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'))
            ->getQuery()
            ->execute();
    }
}
