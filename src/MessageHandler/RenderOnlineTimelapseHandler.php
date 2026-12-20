<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Message\ClaimOnlineTimelapseRender;
use SpeedPuzzling\Web\Message\RecordOnlineTimelapseRendered;
use SpeedPuzzling\Web\Message\RecordOnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseRenderer;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineTimelapseRenderJob;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The time-lapse worker (venue.md §5 "As built: G, pull request 2"; transport `timelapse`, `messenger:consume timelapse`):
 * claims the run's video (ClaimOnlineTimelapseRender - nothing to do = done), renders it (OnlineTimelapseRenderer:
 * the chunks from the own bucket, ffmpeg with a timeout, the MP4 back into the own bucket under the video's key) and
 * records the outcome through a message of its own. A failure is recorded and never thrown back to the transport (no
 * retry loop - the next trigger may take it once more, OnlineTimelapseVideo::MAX_ATTEMPTS). Outside a transaction:
 * ffmpeg runs for up to a minute.
 */
#[AsMessageHandler]
readonly final class RenderOnlineTimelapseHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private OnlineTimelapseRenderer $onlineTimelapseRenderer,
        private OnlineMediaStorage $onlineMediaStorage,
        private LoggerInterface $logger,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(RenderOnlineTimelapse $message): void
    {
        $job = $this->claim($message);
        // What the claim loaded is minutes old once the video is made - the records read the rows again
        $this->entityManager->clear();

        if ($job === null) {
            return;
        }

        try {
            $rendered = $this->onlineTimelapseRenderer->render($job);
        } catch (OnlineTimelapseRenderFailed $e) {
            $this->failed($job, $e->reason, $e);

            return;
        } catch (\Throwable $e) {
            $this->failed($job, 'error', $e);

            return;
        }

        $kept = $this->messageBus->dispatch(new RecordOnlineTimelapseRendered(
            videoId: $job->videoId,
            claimToken: $job->claimToken,
            objectKey: $job->objectKey,
            bytes: $rendered->bytes,
            frames: $rendered->frames,
            durationMs: $rendered->durationMs,
        ))->last(HandledStamp::class)?->getResult();

        if ($kept === true) {
            return;
        }

        // The row went meanwhile (consent withdrawn, the switch off, the account deleted) or another attempt holds it now:
        // nothing of this attempt stays
        try {
            $this->onlineMediaStorage->deleteObjects(OnlineMediaStore::Dedicated, [$job->objectKey]);
        } catch (\Throwable $e) {
            // The daily orphan sweep takes it (SweepOnlineMediaOrphansHandler: no row holds it)
            $this->logger->warning('Deleting a time-lapse video whose row went meanwhile failed - the orphan sweep takes it', [
                'video_id' => $job->videoId,
                'exception' => $e,
            ]);
        }
    }

    private function claim(RenderOnlineTimelapse $message): null|OnlineTimelapseRenderJob
    {
        try {
            $job = $this->messageBus->dispatch(new ClaimOnlineTimelapseRender(
                onlineEntryId: $message->onlineEntryId,
                runStartedAtMs: $message->runStartedAtMs,
                videoId: Uuid::uuid7()->toString(),
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $e) {
            // Another worker took it the same moment (the unique key of entry + run) - it makes the video
            if ($e->getPrevious() instanceof UniqueConstraintViolationException) {
                return null;
            }

            throw $e;
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $job instanceof OnlineTimelapseRenderJob ? $job : null;
    }

    private function failed(OnlineTimelapseRenderJob $job, string $reason, \Throwable $e): void
    {
        // A person should look: the video a participant waits for is not made (a warning = a Sentry issue)
        $this->logger->warning('A time-lapse video could not be made - recorded as failed', [
            'video_id' => $job->videoId,
            'reason' => $reason,
            'chunks' => count($job->chunks),
            'exception' => $e,
        ]);

        $this->messageBus->dispatch(new RecordOnlineTimelapseRenderFailed($job->videoId, $job->claimToken, $reason));
    }
}
