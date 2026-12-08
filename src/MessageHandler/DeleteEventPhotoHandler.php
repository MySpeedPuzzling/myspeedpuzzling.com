<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Removes an event photo (docs/features/galleries.md §4.2):
 * - Official: the event's team or an admin. The row goes now, the object once the removal committed
 *   (DeleteEventPhotoFiles, async - only event photo keys nothing references). The places of the others are left as
 *   they are (gaps are fine: the order reads `sort`, a reorder numbers 1..n again).
 * - Community (E3): its uploader or an admin - the team hides a Community photo, never deletes it. While a report about
 *   it waits for the moderators, the row stays as evidence (removedByUploaderPendingReport: gone for everybody, the
 *   uploader included) and the object with it; resolving the last report deletes both (ResolveContentReportHandler).
 *
 * No purge of cached copies (Q 8).
 */
#[AsMessageHandler]
readonly final class DeleteEventPhotoHandler
{
    public function __construct(
        private EventPhotoRepository $eventPhotoRepository,
        private PlayerRepository $playerRepository,
        private EventPhotosManagement $eventPhotosManagement,
        private ContentReportRepository $contentReportRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     * @throws EventPhotosNotManageable
     */
    public function __invoke(DeleteEventPhoto $message): void
    {
        $photo = $this->eventPhotoRepository->get($message->photoId);
        $player = $this->playerRepository->get($message->playerId);

        if ($photo->kind === EventPhotoKind::Official) {
            $this->eventPhotosManagement->assertManages($player, $photo->competition);
        } else {
            $isUploader = $photo->communityUploader !== null && $photo->communityUploader->id->equals($player->id);

            if (($isUploader === false && $player->isAdmin === false) || $photo->removedByUploaderAt !== null) {
                throw new EventPhotoNotFound();
            }

            if ($this->contentReportRepository->hasPendingAbout(ReportedContentType::EventPhoto, $photo->id->toString())) {
                $photo->removedByUploaderPendingReport($this->clock->now());

                return;
            }
        }

        $path = $photo->path;
        $this->eventPhotoRepository->delete($photo);

        $this->messageBus->dispatch(new DeleteEventPhotoFiles([$path]), [new DispatchAfterCurrentBusStamp()]);
    }
}
