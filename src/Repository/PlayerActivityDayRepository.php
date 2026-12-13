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
use SpeedPuzzling\Web\Value\ClientDevice;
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
    public function recordActivity(UuidInterface $playerId, DateTimeImmutable $now, Platform $platform, null|ClientDevice $device = null): void
    {
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));

        // From the enums, never from input - safe to put into the statement
        $flags = [match ($platform) {
            Platform::Web => 'seen_web',
            Platform::Ios => 'seen_ios',
            Platform::Android => 'seen_android',
        }];

        if ($platform === Platform::Web) {
            $flags[] = match ($device) {
                ClientDevice::WebIos => 'seen_web_ios',
                ClientDevice::WebAndroid => 'seen_web_android',
                ClientDevice::WebComputer => 'seen_web_computer',
                default => 'seen_web',
            };
            $flags = array_values(array_unique($flags));
        }

        $set = implode(', ', array_map(static fn (string $flag): string => "{$flag} = true", $flags));
        $missing = implode(' OR ', array_map(static fn (string $flag): string => "player_activity_day.{$flag} = false", $flags));

        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO player_activity_day (id, player_id, day, first_seen_at, seen_web, seen_ios, seen_android, seen_web_ios, seen_web_android, seen_web_computer)
             VALUES (:id, :playerId, :day, :firstSeenAt, :seenWeb, :seenIos, :seenAndroid, :seenWebIos, :seenWebAndroid, :seenWebComputer)
             ON CONFLICT (player_id, day) DO UPDATE SET {$set}
             WHERE {$missing}",
            [
                'id' => Uuid::uuid7()->toString(),
                'playerId' => $playerId->toString(),
                'day' => $utcNow->format('Y-m-d'),
                'firstSeenAt' => $utcNow->format('Y-m-d H:i:sP'),
                'seenWeb' => in_array('seen_web', $flags, true),
                'seenIos' => in_array('seen_ios', $flags, true),
                'seenAndroid' => in_array('seen_android', $flags, true),
                'seenWebIos' => in_array('seen_web_ios', $flags, true),
                'seenWebAndroid' => in_array('seen_web_android', $flags, true),
                'seenWebComputer' => in_array('seen_web_computer', $flags, true),
            ],
            [
                'seenWeb' => ParameterType::BOOLEAN,
                'seenIos' => ParameterType::BOOLEAN,
                'seenAndroid' => ParameterType::BOOLEAN,
                'seenWebIos' => ParameterType::BOOLEAN,
                'seenWebAndroid' => ParameterType::BOOLEAN,
                'seenWebComputer' => ParameterType::BOOLEAN,
            ],
        );
    }

    /**
     * The first day (its first request) the player was seen in the app - the raw rows reach back 24 months.
     */
    public function firstSeenInApp(UuidInterface $playerId, Platform $platform): null|DateTimeImmutable
    {
        $first = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(PlayerActivityDay::class, 'a')
            ->where('a.player = :player')
            ->andWhere($platform === Platform::Ios ? 'a.seenIos = true' : 'a.seenAndroid = true')
            ->setParameter('player', $playerId->toString())
            ->orderBy('a.day', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $first instanceof PlayerActivityDay ? $first->firstSeenAt : null;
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
