<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * Somebody's participant in a live video room at RealtimeKit (docs/features/online-competitions/venue.md §2.3): one
 * per person and room, one key per device (RealtimeKitKeys). `customParticipantId` is what every device in the room
 * sees: `p:{participant id}` for a puzzler, `h:{random id of LiveVideoHost}` for a host, `s:{random}` for a hidden
 * viewer - never a player's id. Kept so another device gets a key of the same participant and a ban can delete it
 * (RemoveFromLiveVideo) - deleting it at RealtimeKit is the only way to take somebody out for good (§2.1).
 */
#[Entity]
#[UniqueConstraint(columns: ['room_id', 'custom_participant_id'])]
class LiveVideoMember
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LiveVideoRoom $room,
        #[Immutable]
        #[Column(length: 80)]
        public string $customParticipantId,
        #[Immutable]
        #[Column(length: 64)]
        public string $providerParticipantId,
        // puzzler | host | viewer (LiveVideoRole)
        #[Immutable]
        #[Column(length: 16)]
        public string $role,
        // Which name RealtimeKit has (nameHash(), not the name itself): another one now is sent before the next key
        #[Column(length: 32)]
        public string $nameHash,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public static function nameHash(string $name): string
    {
        return hash('xxh128', $name);
    }

    public function isNamed(string $name): bool
    {
        return $this->nameHash === self::nameHash($name);
    }

    /**
     * RealtimeKit has the new name
     */
    public function renamed(string $name): void
    {
        $this->nameHash = self::nameHash($name);
    }
}
