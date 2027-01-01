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
 * sees: a random number (LiveVideoIdentity) - `p:{random}` for a puzzler, one per person and event day, `h:{random id
 * of LiveVideoHost}` for a host, `s:{random}` for a hidden viewer, `l:{random}` for a participant who only hears the hosts
 * (a second row of theirs beside the `p:` one, role `viewer`). Who a puzzler's number is, only this row knows:
 * `participant` and `day`, the event day the number is for (RealtimeKitKeys::participantKey(), OnlinePeople). Kept so
 * another device gets a key of the same participant and a ban can delete it (RemoveFromLiveVideo) - deleting it at
 * RealtimeKit is the only way to take somebody out for good (§2.1). RealtimeKit shows every participant as `Guest`
 * (RealtimeKitApi::NEUTRAL_NAME); a name never leaves us.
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
        // Left over from when RealtimeKit got names: the hash of RealtimeKitApi::NEUTRAL_NAME for every row now, dropped in
        // a later release (blue-green, docs/TODO.md)
        #[Immutable]
        #[Column(length: 32)]
        public string $nameHash,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        // Who a puzzler's number is - null for a host, a viewer and a row of an older release
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $participant = null,
        // The event day the number is for (LiveVideoScope::day()), with $participant
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $day = null,
    ) {
    }
}
