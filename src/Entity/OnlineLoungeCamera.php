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
 *   read lists it. `customParticipantId` = their id in the day's video rooms, `presenceRoundId` the
 *   round they were in and `presenceKey` the device it was turned on from. That device not beating in the event for
 *   LiveVideoVoices::GONE_AFTER_MS, in whatever round its page is by now: not shown any more, also once it is back - their
 *   own "Camera" shows it again. Another device of theirs keeps nothing;
 * - **stopped by a host** (`stoppedAt` set): not shown, and the person's own "Camera" is refused (`camera_stopped`)
 *   until a host allows it again - then it is turned off (below): the person turns it on, never the host's Allow;
 * - **turned off by the person** (`turnedOffAt` set): not shown, and kept - their last choice, whichever of their devices
 *   made it, so "camera as it was" never turns it back on by itself (ApiVenueController `me.cameraAsItWas`). Their own
 *   "Camera" shows it again.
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
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 80, nullable: true)]
        public null|string $customParticipantId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $shownAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 36, nullable: true)]
        public null|string $presenceRoundId = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 80, nullable: true)]
        public null|string $presenceKey = null,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $stoppedAt = null,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $stoppedBy = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $turnedOffAt = null,
    ) {
    }

    /**
     * The person's own "Turn my camera off": not shown, and remembered as their choice
     */
    public function turnOff(DateTimeImmutable $at): void
    {
        $this->turnedOffAt = $at;
    }

    /**
     * Off because they solve a round in advance (AdvanceCamera) - it stays off like their own "off", but they did not tap:
     * no device is kept, so once that round has ended their page says that the camera can be turned on again (ApiVenueController
     * `me.cameraAgain`)
     */
    public function takenOff(DateTimeImmutable $at): void
    {
        $this->turnedOffAt = $at;
        $this->presenceKey = null;
    }

    /**
     * A host's "Allow camera" after their stop: the person may show it again - turned off until they do (an Allow never
     * switches anybody's camera on)
     */
    public function allowAgain(DateTimeImmutable $at): void
    {
        $this->stoppedAt = null;
        $this->stoppedBy = null;
        $this->turnedOffAt = $at;
    }

    public function isStopped(): bool
    {
        return $this->stoppedAt !== null;
    }

    public function isTurnedOff(): bool
    {
        return $this->stoppedAt === null && $this->turnedOffAt !== null;
    }

    /**
     * A host's "Stop camera": not shown any more, and the person's own Camera is refused until a host allows it again
     */
    public function stopBy(null|Player $host, DateTimeImmutable $at): void
    {
        $this->stoppedAt = $at;
        $this->stoppedBy = $host;
    }

    /**
     * Shown again from another page than the one it was shown from - the person's link of a later round of the day, another
     * device, the same one after it was gone, a new video id: the row is one per person and lounge, so it follows the page
     * that asks now. Without this a row of a page that is gone (LoungeVenue::shownOf() leaves it out) would keep the camera off
     * for good. A camera the person turned off is shown again the same way. Not for a host's stop: that one is refused
     * before (ShowLoungeCameraHandler).
     */
    public function shownAgainFrom(string $customParticipantId, string $presenceRoundId, string $presenceKey, DateTimeImmutable $at): void
    {
        $this->turnedOffAt = null;
        $this->customParticipantId = $customParticipantId;
        $this->presenceRoundId = $presenceRoundId;
        $this->presenceKey = $presenceKey;
        $this->shownAt = $at;
    }

    /**
     * Is it the page that asks now (the same video id, round and device)?
     */
    public function isFrom(string $customParticipantId, string $presenceRoundId, string $presenceKey): bool
    {
        return $this->customParticipantId === $customParticipantId
            && $this->presenceRoundId === $presenceRoundId
            && $this->presenceKey === $presenceKey;
    }

    public function isShown(): bool
    {
        return $this->stoppedAt === null && $this->turnedOffAt === null;
    }
}
