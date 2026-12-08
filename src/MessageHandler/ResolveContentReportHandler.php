<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ContentReportNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\ResolveContentReport;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * An admin resolves or dismisses a content report (docs/features/content-reports.md). An event photo its uploader
 * deleted while this report waited (kept as evidence, docs/features/galleries.md §4.2) goes now - row and object -
 * once no other report about it waits.
 */
#[AsMessageHandler]
readonly final class ResolveContentReportHandler
{
    public function __construct(
        private ContentReportRepository $contentReportRepository,
        private PlayerRepository $playerRepository,
        private EventPhotoRepository $eventPhotoRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ContentReportNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ResolveContentReport $message): void
    {
        $report = $this->contentReportRepository->get($message->reportId);
        $admin = $this->playerRepository->get($message->adminId);

        $report->resolve($admin, $message->status, $message->adminNote, $this->clock->now());

        if ($report->subjectType === ReportedContentType::EventPhoto) {
            $this->deleteEvidenceNoLongerNeeded($report->subjectId, $report->id->toString());
        }
    }

    private function deleteEvidenceNoLongerNeeded(string $photoId, string $reportId): void
    {
        try {
            $photo = $this->eventPhotoRepository->get($photoId);
        } catch (EventPhotoNotFound) {
            return;
        }

        if ($photo->removedByUploaderAt === null || $this->contentReportRepository->hasPendingAbout(ReportedContentType::EventPhoto, $photoId, $reportId)) {
            return;
        }

        $path = $photo->path;
        $this->eventPhotoRepository->delete($photo);

        $this->messageBus->dispatch(new DeleteEventPhotoFiles([$path]), [new DispatchAfterCurrentBusStamp()]);
    }
}
