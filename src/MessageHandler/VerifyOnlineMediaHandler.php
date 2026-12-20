<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMediaObjectMissing;
use SpeedPuzzling\Web\Message\CheckOnlineFinishPhoto;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineCvSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineFinishPictureArrived;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineStoreBreaker;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * After a phone reported an evidence object uploaded (`media.uploaded`): is it really in its store, and is it what was
 * declared - the review uses only what was checked (README §5.11). Async (config/packages/messenger.php): a HEAD
 * request to object storage never holds up the phone's request.
 * - As declared (the size, the content type, within OnlineEntryQuota::MAX_MEDIA_BYTES) → verifiedBytes; a finish photo
 *   (`candidate`, `button`, `end`) verified by this call - not before - then goes to the completeness check while it is
 *   on (CheckOnlineFinishPhoto, Phase 3 - after the commit, async); a Done that waited for its pictures is looked at again
 *   (OnlineFinishPictureArrived, venue.md §4).
 * - Anything else is deleted from the store and stays unverified, with a warning: the presigned URL is signed for the
 *   declared type and length, so only a store that does not check signed headers lets it through.
 * - A missing object fails the message (OnlineMediaObjectMissing), so the async transport tries again later.
 * - A store that does not answer counts as the server's failure for the circuit breaker, and is tried again too.
 * - A media deleted meanwhile (pruned, its participant removed with the round) has nothing left to check.
 */
#[AsMessageHandler]
readonly final class VerifyOnlineMediaHandler
{
    // assets/online/timelapse.js FRAMES_PER_CHUNK - a chunk with fewer is the last of a capture
    public const int TIMELAPSE_FRAMES_PER_CHUNK = 20;

    public function __construct(
        private OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private OnlineMediaStorage $onlineMediaStorage,
        private OnlineStoreBreaker $onlineStoreBreaker,
        private LoggerInterface $logger,
        private MessageBusInterface $messageBus,
        private OnlineCvSettings $onlineCvSettings,
        private OnlineFinishPictureArrived $onlineFinishPictureArrived,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
    ) {
    }

    /**
     * @throws OnlineMediaObjectMissing
     */
    public function __invoke(VerifyOnlineMedia $message): void
    {
        try {
            $media = $this->onlineEntryMediaRepository->get($message->mediaId);
        } catch (OnlineEntryMediaNotFound) {
            return;
        }

        try {
            $object = $this->onlineMediaStorage->inspect($media);
        } catch (\Throwable $e) {
            $this->onlineStoreBreaker->recordFailure($media->store, OnlineStoreBreaker::SERVER);

            throw $e;
        }

        if ($object === null) {
            throw new OnlineMediaObjectMissing($message->mediaId);
        }

        $problem = self::problem($media, $object);

        if ($problem === null) {
            // Verified before (the phone reported the upload again, the transport delivered this twice): the check was
            // sent then - `check-round` sends what still has none
            $newlyVerified = $media->verifiedBytes === null;
            $media->markVerified($object->bytes);

            // A solve recorded in advance (venue-parts.md §7): a host looks at it, its video is asked for when it is sent -
            // nothing of it may wake up what belongs to the live round
            if ($media->advanceRun !== null) {
                return;
            }

            if ($newlyVerified && $media->kind->isFinishPhoto() && $this->onlineCvSettings->isOn()) {
                $this->messageBus->dispatch(new CheckOnlineFinishPhoto($media->id->toString()), [new DispatchAfterCurrentBusStamp()]);
            }

            if ($newlyVerified) {
                $this->onlineFinishPictureArrived->lookAgain($media);
            }

            // A shorter chunk = the phone stopped taking pictures (Done, the time is up, the camera went): perhaps the
            // run's last, and the time-lapse video is due before the 3 minutes after Done (venue.md §5) - asked once
            // Done's undo window is over (a mis-tap taken back must not end the video there)
            if (
                $newlyVerified
                && $media->kind === OnlineMediaKind::TimelapseChunk
                && $media->runStartedAtMs !== null
                && count($media->manifest ?? []) < self::TIMELAPSE_FRAMES_PER_CHUNK
                && $this->onlineTimelapseSettings->isOn()
            ) {
                $this->messageBus->dispatch(
                    new PlanOnlineTimelapseRender($media->onlineEntry->id->toString(), $media->runStartedAtMs, lastChunk: true),
                    [new DelayStamp(OnlineAutoConfirmTiming::DELAY_MS), new DispatchAfterCurrentBusStamp()],
                );
            }

            return;
        }

        try {
            $this->onlineMediaStorage->delete($media);
        } catch (\Throwable $e) {
            $this->logger->warning('Deleting an online evidence object that is not as declared failed', [
                'media_id' => $media->id->toString(),
                'exception' => $e,
            ]);
        }

        $this->logger->warning('An online evidence object was not as declared - deleted, left unverified', [
            'media_id' => $media->id->toString(),
            'problem' => $problem,
            'declared_bytes' => $media->declaredBytes,
            'stored_bytes' => $object->bytes,
            'declared_type' => $media->contentType,
            'stored_type' => $object->contentType,
        ]);
    }

    private static function problem(OnlineEntryMedia $media, OnlineMediaObject $object): null|string
    {
        if ($object->bytes > OnlineEntryQuota::MAX_MEDIA_BYTES) {
            return 'too_large';
        }

        if ($object->bytes !== $media->declaredBytes) {
            return 'size';
        }

        // `image/jpeg; charset=…` is still image/jpeg
        $storedType = $object->contentType === null ? null : strtolower(trim(explode(';', $object->contentType)[0]));

        if ($storedType !== null && $storedType !== strtolower($media->contentType)) {
            return 'content_type';
        }

        return null;
    }
}
