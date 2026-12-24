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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A commentator seat of an event day's Broadcast (docs/features/online-competitions/venue-parts.md §3 "As built: A0";
 * the messages that add and remove one come with PR B3): somebody in the Broadcast without being on the participants'
 * Stage, at most 4 a day.
 * - `host` = a host's seat (their account; `tokenHash` null), null = a seat by link (`label` such as "Anna -
 *   commentary", `tokenHash` = the hash of the link's 32 random bytes, the link shown once);
 * - `publicId`: the seat's random number in the day's hall - its video id `k:{publicId}` (LiveVideoIdentity::commentator(),
 *   never `h:`: a host page plays every `h:` that is not a call as a stage voice). Nothing of ours reaches RealtimeKit;
 * - on air = the seat (StageSource::seat()) in the broadcast row's `on_air`; `removedAt` ends the seat for good.
 */
#[Entity]
#[Index(columns: ['competition_id', 'day'])]
class OnlineBroadcastSeat
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $removedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Player $host,
        #[Column(length: 60)]
        public string $label,
        #[Immutable]
        #[Column(length: 64, nullable: true)]
        public null|string $tokenHash,
        #[Immutable]
        #[Column(length: 32, unique: true)]
        public string $publicId,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function isRemoved(): bool
    {
        return $this->removedAt !== null;
    }

    public function remove(DateTimeImmutable $now): void
    {
        $this->removedAt ??= $now;
    }
}
