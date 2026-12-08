<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\EventPhoto;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\EventCommunityUploadsClosed;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Message\RecordEventPhoto;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotoNotifications;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosHold;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Records the row of an event photo AddEventPhoto stored (docs/features/galleries.md §4.2) - under the event's lock
 * (RecordEventPhoto is SerializedByLock), so the cap holds for uploads running side by side: checked again here. An
 * official photo takes the place after the last one. Held for a reveal (§3.3, D16) when a round of the event keeps a
 * puzzle's picture back at this moment (EventPhotosHold::isOn()) - decided once, never changed later; the same for
 * both kinds.
 *
 * A Community photo (E3): checked again that Community uploads are on and the event publicly visible, and the
 * uploader's cap per event; the organisers are told (EventPhotoNotifications - one unread per event, no uploader named).
 */
#[AsMessageHandler]
readonly final class RecordEventPhotoHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private EventPhotoRepository $eventPhotoRepository,
        private EventPhotosHold $eventPhotosHold,
        private EventPhotosFeature $eventPhotosFeature,
        private EventPhotoNotifications $eventPhotoNotifications,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws EventPhotoLimitReached
     * @throws EventCommunityUploadsClosed
     */
    public function __invoke(RecordEventPhoto $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $uploader = $this->playerRepository->get($message->playerId);

        if ($message->kind === EventPhotoKind::Community) {
            $this->recordCommunity($message, $competition, $uploader);

            return;
        }

        if ($this->eventPhotoRepository->countOfKind($message->competitionId, $message->kind) >= EventPhotoLimits::OFFICIAL_PER_EVENT) {
            throw new EventPhotoLimitReached();
        }

        $last = 0;

        foreach ($this->eventPhotoRepository->officialOf($message->competitionId) as $photo) {
            $last = max($last, $photo->sort ?? 0);
        }

        $this->eventPhotoRepository->save(new EventPhoto(
            id: Uuid::fromString($message->photoId),
            competition: $competition,
            kind: $message->kind,
            uploader: $uploader,
            path: $message->path,
            uploadMetadata: $message->uploadMetadata,
            rightsConfirmedAt: $message->rightsConfirmedAt,
            createdAt: $this->clock->now(),
            heldForReveal: $this->eventPhotosHold->isOn($message->competitionId),
            sort: $last + 1,
        ));
    }

    /**
     * @throws EventPhotoLimitReached
     * @throws EventCommunityUploadsClosed
     */
    private function recordCommunity(RecordEventPhoto $message, Competition $competition, Player $uploader): void
    {
        if ($this->eventPhotosFeature->areCommunityUploadsEnabled() === false || $competition->isPubliclyVisible() === false) {
            throw new EventCommunityUploadsClosed();
        }

        if ($this->eventPhotoRepository->countCommunityFrom($message->competitionId, $message->playerId) >= EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT) {
            throw new EventPhotoLimitReached();
        }

        $now = $this->clock->now();

        $this->eventPhotoRepository->save(new EventPhoto(
            id: Uuid::fromString($message->photoId),
            competition: $competition,
            kind: EventPhotoKind::Community,
            uploader: $uploader,
            path: $message->path,
            uploadMetadata: $message->uploadMetadata,
            rightsConfirmedAt: $message->rightsConfirmedAt,
            createdAt: $now,
            heldForReveal: $this->eventPhotosHold->isOn($message->competitionId),
        ));

        $this->eventPhotoNotifications->added($competition, $uploader, $now);
    }
}
