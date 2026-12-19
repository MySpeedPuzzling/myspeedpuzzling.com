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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * Somebody's camera in a lounge (docs/features/online-competitions/venue-parts.md §4 "As built: F2"), one row per
 * person and lounge (`scope` = the day's hall):
 * - **shown** (`stoppedAt` null): the server lets the lounge see this camera - pages subscribe only to the cameras the
 *   venue answer lists (LoungeCameras), and the person's own page publishes it for the lounge only while a fresh venue
 *   read lists it. `customParticipantId` = their id in the day's video rooms, `presenceRoundId` / `presenceKey` where
 *   their page's heartbeat is recorded - a page gone for LiveVideoVoices::GONE_AFTER_MS is not shown any more;
 * - **stopped by a host** (`stoppedAt` set): not shown, and the person's own "Camera" is refused (`camera_stopped`)
 *   until a host allows it again (the row goes) - so "camera as it was" never turns it back on by itself.
 *
 * The round's own puzzle camera to the hosts is not this: it goes on by the round's rules whatever this row says.
 * Written under LoungeLock only.
 */
#[Entity]
#[UniqueConstraint(name: 'online_lounge_camera_scope_participant', columns: ['scope', 'participant_id'])]
#[Index(name: 'online_lounge_camera_shown_at', columns: ['shown_at'])]
class OnlineLoungeCamera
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
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[Column(length: 80, nullable: true)]
        public null|string $customParticipantId,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $shownAt,
        #[Immutable]
        #[Column(length: 36, nullable: true)]
        public null|string $presenceRoundId = null,
        #[Immutable]
        #[Column(length: 80, nullable: true)]
        public null|string $presenceKey = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $stoppedAt = null,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $stoppedBy = null,
    ) {
    }

    /**
     * A host's "Stop camera": not shown any more, and the person's own Camera is refused until a host allows it again
     */
    public function stopBy(null|Player $host, DateTimeImmutable $at): void
    {
        $this->stoppedAt = $at;
        $this->stoppedBy = $host;
    }

    public function isShown(): bool
    {
        return $this->stoppedAt === null;
    }
}
