<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Message\RecordOnlineTimelapseRendered;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseRenderer;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The MP4 is in the own bucket: its media row (`timelapse_video`, the video's id, verified - the worker wrote it), the
 * video ready, and "Your time-lapse is ready" (venue.md §5) in the bell + a push (NotificationCreated) for a signed-in
 * owner whose link is proven - a guest finds it on the compete page only. Answers false when the video is not kept: its
 * row went meanwhile, another attempt holds the claim now (this one went stale and the row was taken again - the row
 * stays the other attempt's), or the participant no longer wants the time-lapse (the row goes now) - the worker deletes
 * the object.
 */
#[AsMessageHandler]
readonly final class RecordOnlineTimelapseRenderedHandler
{
    public function __construct(
        private OnlineTimelapseVideoRepository $onlineTimelapseVideoRepository,
        private OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordOnlineTimelapseRendered $message): bool
    {
        // Read again and locked: the worker's claim loaded the row minutes ago, and a withdrawal may have deleted it since
        // (RenderOnlineTimelapseHandler clears what the claim loaded, so the participant is read again too)
        $video = $this->onlineTimelapseVideoRepository->findForUpdate($message->videoId);

        if ($video === null || $video->isClaimedBy($message->claimToken) === false) {
            return false;
        }

        $participant = $video->onlineEntry->entry->participant;

        if ($video->advanceRun !== null ? $participant->hasWithdrawnOnlineMediaConsent() : $participant->wantsOnlineTimelapse() === false) {
            $this->onlineTimelapseVideoRepository->delete($video);

            return false;
        }

        if ($video->status === OnlineTimelapseVideoStatus::Ready) {
            // Recorded before by this very attempt (its message handled twice): the same key, kept
            return true;
        }

        $now = $this->clock->now();

        $media = new OnlineEntryMedia(
            id: $video->id,
            onlineEntry: $video->onlineEntry,
            kind: OnlineMediaKind::TimelapseVideo,
            takenMs: $video->runStartedAtMs,
            store: OnlineMediaStore::Dedicated,
            objectKey: $message->objectKey,
            contentType: OnlineTimelapseRenderer::CONTENT_TYPE,
            declaredBytes: $message->bytes,
            createdAt: $now,
            runStartedAtMs: $video->runStartedAtMs,
            advanceRun: $video->advanceRun,
        );
        $media->markUploaded((int) ($now->format('U.u') * 1000));
        $media->markVerified($message->bytes);
        $this->onlineEntryMediaRepository->save($media);

        $video->markReady($media, $now, $message->frames, $message->durationMs);

        // The video of a solve recorded in advance is on the page of the run; the bell's link leads to the round's videos,
        // where it is not before the round is over
        if ($video->advanceRun === null && $participant->player !== null && $participant->isProvenToBeThePlayers()) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $participant->player,
                type: NotificationType::OnlineTimelapseReady,
                notifiedAt: $now,
                targetCompetitionRound: $video->onlineEntry->entry->round,
            ));
        }

        return true;
    }
}
