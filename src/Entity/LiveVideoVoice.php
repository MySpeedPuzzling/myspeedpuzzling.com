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
 * Somebody who may be heard in a live video room now (docs/features/online-competitions/venue.md §2.2 "Who may be
 * heard"): a page subscribes to and plays only the voices of this list (LiveVideoVoices) - hosts are always on it, the
 * rest is added and taken away by a host (AllowLiveVideoVoice / StopLiveVideoVoice). Somebody who opens a microphone
 * without being on it is heard by nobody. `scope` is the room's (LiveVideoScope), also before its meeting exists.
 *
 * In a lounge (venue-parts.md §4 "Who may be heard") a row is an open microphone: `participant` is whose it is, and
 * `presenceRoundId` / `presenceKey` the page it was opened from. No page of the person beating in the event for
 * LiveVideoVoices::GONE_AFTER_MS (OnlinePresence::devicesOfPeople()) frees the place. Rows of the hall are written under
 * LoungeLock only.
 */
#[Entity]
#[UniqueConstraint(columns: ['scope', 'custom_participant_id'])]
class LiveVideoVoice
{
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
        #[Column(length: 120)]
        public string $scope,
        #[Immutable]
        #[Column(length: 80)]
        public string $customParticipantId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $allowedBy,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $allowedAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CompetitionParticipant $participant = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 36, nullable: true)]
        public null|string $presenceRoundId = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 80, nullable: true)]
        public null|string $presenceKey = null,
    ) {
    }

    /**
     * Opened anew - by its person's tap or a host's "Let speak" - after it counted no longer: opened before a round of theirs
     * (LoungeAccess::countingAmong()), or its page was gone. The same row, one per person and room
     */
    public function openedAgain(null|Player $allowedBy, DateTimeImmutable $at, null|string $presenceRoundId, null|string $presenceKey): void
    {
        $this->allowedBy = $allowedBy;
        $this->allowedAt = $at;
        $this->presenceRoundId = $presenceRoundId;
        $this->presenceKey = $presenceKey;
    }
}
