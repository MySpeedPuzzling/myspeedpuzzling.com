<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\Platform;

/**
 * One row per player and app (iOS, Android) they were ever signed in on (docs/features/activity-analytics.md "Apps and
 * web devices"): since when, until when, with which version, and who they were on the first day. Outlives the 24 months
 * of player_activity_day. No device id, no model - two iPhones of one player are one row.
 *
 * Written by PlayerAppRepository::recordSeen() (an upsert), once per player, app and day.
 */
#[Entity]
#[Table(name: 'player_app')]
#[UniqueConstraint(columns: ['player_id', 'platform'])]
#[Index(columns: ['first_seen_at'])]
class PlayerApp
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // Deleting the player takes the row with it
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        // Never Platform::Web
        #[Immutable]
        #[Column(length: 16, enumType: Platform::class)]
        public Platform $platform,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $firstSeenAt,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $lastSeenAt,
        // `1.0.0 (1421)`, as PlatformDetector::appVersionWithBuild() reads it
        #[Immutable]
        #[Column(length: 48, nullable: true)]
        public null|string $firstVersion,
        #[Immutable]
        #[Column(length: 48, nullable: true)]
        public null|string $lastVersion,
        // Null when the first day was before this was recorded (the testers of December 2026)
        #[Immutable]
        #[Column(length: 16, nullable: true, enumType: AppUserType::class)]
        public null|AppUserType $startedAs,
    ) {
    }
}
