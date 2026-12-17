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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A code that brings a second device to a participant's personal link (docs/features/online-competitions/venue.md §4):
 * the first device shows it with a QR code, the second types it at `/pair`. Six characters without look-alikes
 * (OnlinePairingCodeText), valid for OnlinePairingCodeText::VALID_SECONDS and once. Only its SHA-256 is stored - the
 * code itself is never kept, logged or put in a URL the server sees (the QR code carries it after `#`). `tokenHash` is
 * the SHA-256 of the personal link it was made for: a link made anew meanwhile (RegenerateOnlineToken) is not handed out
 * by an old code.
 *
 * A used code is also the server's record that two devices belong together (OnlineDevicePairs): `deviceId` showed it,
 * `usedByDeviceId` typed it. Only such devices count as a pairing - in the entry's devices, the review's flags and the
 * automatic confirmation.
 */
#[Entity]
class OnlinePairingCode
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $usedAt = null;

    // Null: not used, or used by a page that did not say which device it is (nothing is paired then)
    #[Column(length: 64, nullable: true)]
    public null|string $usedByDeviceId = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[Column(length: 64, unique: true)]
        public string $codeHash,
        #[Immutable]
        #[Column(length: 64)]
        public string $tokenHash,
        #[Immutable]
        #[Column(length: 64)]
        public string $deviceId,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $expiresAt,
    ) {
    }

    public function use(DateTimeImmutable $at, null|string $byDeviceId): void
    {
        $this->usedAt = $at;
        // A device typing its own code pairs with nobody
        $this->usedByDeviceId = $byDeviceId === $this->deviceId ? null : $byDeviceId;
    }
}
