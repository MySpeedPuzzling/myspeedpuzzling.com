<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\PlayerApp;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\Platform;

readonly final class PlayerAppRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function exists(UuidInterface $playerId, Platform $platform): bool
    {
        return $this->entityManager->getRepository(PlayerApp::class)->count([
            'player' => $playerId->toString(),
            'platform' => $platform,
        ]) > 0;
    }

    /**
     * An upsert instead of persist(), as in PlayerActivityDayRepository: two first requests of one launch must not
     * meet at the unique index. A known app only moves `last_seen_at` and the version.
     */
    public function recordSeen(
        UuidInterface $playerId,
        Platform $platform,
        DateTimeImmutable $now,
        DateTimeImmutable $firstSeenAt,
        null|string $version,
        null|AppUserType $startedAs,
    ): void {
        $utc = new DateTimeZone('UTC');

        $this->entityManager->getConnection()->executeStatement(
            <<<SQL
INSERT INTO player_app (id, player_id, platform, first_seen_at, last_seen_at, first_version, last_version, started_as)
VALUES (:id, :playerId, :platform, :firstSeenAt, :now, :version, :version, :startedAs)
ON CONFLICT (player_id, platform) DO UPDATE
SET last_seen_at = GREATEST(player_app.last_seen_at, EXCLUDED.last_seen_at),
    last_version = COALESCE(EXCLUDED.last_version, player_app.last_version)
SQL,
            [
                'id' => Uuid::uuid7()->toString(),
                'playerId' => $playerId->toString(),
                'platform' => $platform->value,
                'firstSeenAt' => $firstSeenAt->setTimezone($utc)->format('Y-m-d H:i:sP'),
                'now' => $now->setTimezone($utc)->format('Y-m-d H:i:sP'),
                'version' => $version,
                'startedAs' => $startedAs?->value,
            ],
        );
    }
}
