<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMediaConsentWithdrawn;
use SpeedPuzzling\Web\Exceptions\OnlineMediaPendingLimitReached;
use SpeedPuzzling\Web\Exceptions\OnlineMediaQuotaExceeded;
use SpeedPuzzling\Web\Message\RegisterAdvanceMedia;
use SpeedPuzzling\Web\Query\GetOnlineEntryUsage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RegisterAdvanceMediaHandler
{
    // A picture taken a moment after the end (the photo at time-up, the last chunk of a Done at the limit)
    private const int AFTER_END_MS = 60_000;
    // The phone's clock may be a little off the server's
    private const int CLOCK_SLACK_MS = 5_000;

    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineEntryMediaRepository $mediaRepository,
        private GetOnlineEntryUsage $getOnlineEntryUsage,
        private AdvanceSolving $advanceSolving,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     * @throws OnlineMediaConsentWithdrawn
     * @throws OnlineMediaQuotaExceeded
     * @throws OnlineMediaPendingLimitReached
     */
    public function __invoke(RegisterAdvanceMedia $message): OnlineEntryMedia
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $run = $this->runRepository->getToChange($message->roundId, $message->runId);
        $latest = $this->advanceSolving->runOf($message->roundId, $participant);

        if ($latest === null || $latest->onlineEntry->id->equals($run->onlineEntry->id) === false) {
            throw new OnlineAdvanceRunNotFound();
        }

        if ($participant->hasWithdrawnOnlineMediaConsent() || $run->onlineEntry->entry->participant->hasWithdrawnOnlineMediaConsent()) {
            throw new OnlineMediaConsentWithdrawn();
        }

        $this->admit($run, $message);

        $now = $this->clock->now();
        $timelapse = $message->kind === OnlineMediaKind::TimelapseChunk;
        $superseded = $this->superseded($run, $message->supersededMediaId);
        $pendingSince = $now->modify(sprintf('-%d seconds', OnlineEntryQuota::PENDING_MEDIA_WINDOW_SECONDS));
        $usage = $this->getOnlineEntryUsage->media($run->onlineEntry->id->toString(), $pendingSince, $timelapse, $run->id->toString());
        $replaces = $superseded !== null && ($superseded->kind === OnlineMediaKind::TimelapseChunk) === $timelapse;
        // An abandoned chunk counts toward neither the chunks nor the bytes, an abandoned photo does - as in a live round
        $counted = $usage['media'] - ($replaces && $timelapse ? 1 : 0);
        $bytes = $usage['bytes'] - ($replaces && $timelapse ? $superseded->declaredBytes : 0);

        if (
            $counted >= ($timelapse ? OnlineEntryQuota::MAX_TIMELAPSE_CHUNKS_PER_ENTRY : OnlineEntryQuota::MAX_MEDIA_PER_ENTRY)
            || ($timelapse && $usage['abandoned'] >= OnlineEntryQuota::MAX_TIMELAPSE_RETRIES_PER_ENTRY)
            || $bytes + $message->bytes > ($timelapse ? OnlineEntryQuota::MAX_TIMELAPSE_BYTES_PER_ENTRY : OnlineEntryQuota::MAX_MEDIA_BYTES_PER_ENTRY)
        ) {
            throw new OnlineMediaQuotaExceeded();
        }

        $pending = $usage['pending'] - ($replaces && $superseded->createdAt > $pendingSince ? 1 : 0);

        if ($pending >= ($timelapse ? OnlineEntryQuota::MAX_PENDING_TIMELAPSE_CHUNKS_PER_ENTRY : OnlineEntryQuota::MAX_PENDING_MEDIA_PER_ENTRY)) {
            throw new OnlineMediaPendingLimitReached();
        }

        $superseded?->markAbandoned($now);
        $holder = $run->onlineEntry->entry->participant;

        $media = new OnlineEntryMedia(
            id: Uuid::fromString($message->mediaId),
            onlineEntry: $run->onlineEntry,
            kind: $message->kind,
            takenMs: $message->takenMs,
            // All of it in the venue's own bucket: a run needs the time-lapse on, which needs that bucket
            store: OnlineMediaStore::Dedicated,
            // Under the holder's prefix like every picture of a live round: withdrawal and account deletion list it
            objectKey: sprintf(
                'online/%s/%s/%s/%s.%s',
                $holder->competition->id->toString(),
                $run->onlineEntry->entry->round->id->toString(),
                $holder->id->toString(),
                strtolower($message->mediaId),
                $timelapse ? 'mjpeg' : 'jpg',
            ),
            contentType: $message->contentType,
            declaredBytes: $message->bytes,
            createdAt: $now,
            relatedEventId: $message->relatedEventId === null ? null : Uuid::fromString($message->relatedEventId),
            runStartedAtMs: $timelapse ? $run->startedAtMs : null,
            advanceRun: $run,
        );
        $this->mediaRepository->save($media);

        return $media;
    }

    /**
     * The box with the code while the run is prepared; every other picture from its own time on the clock, until a host has
     * decided (the uploads of a page that was offline come after the sending)
     *
     * @throws OnlineAdvanceRefused
     */
    private function admit(OnlineAdvanceRun $run, RegisterAdvanceMedia $message): void
    {
        if ($message->kind === OnlineMediaKind::Start) {
            if ($run->status !== OnlineAdvanceRunStatus::Prepared) {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_RUNNING);
            }

            return;
        }

        if (
            in_array($message->kind, [OnlineMediaKind::TimelapseChunk, OnlineMediaKind::Button, OnlineMediaKind::End], true) === false
            || in_array($run->status, [OnlineAdvanceRunStatus::Running, OnlineAdvanceRunStatus::Sent], true) === false
            || $run->startedAtMs === null
            || $run->endsAtMs === null
            // The countdown is filmed too: the box is opened on camera
            || $message->takenMs < $run->startedAtMs - OnlineAdvanceRun::COUNTDOWN_SECONDS * 1000 - self::CLOCK_SLACK_MS
            || $message->takenMs > $run->endsAtMs + self::AFTER_END_MS
        ) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_RUNNING);
        }
    }

    private function superseded(OnlineAdvanceRun $run, null|string $mediaId): null|OnlineEntryMedia
    {
        if ($mediaId === null) {
            return null;
        }

        try {
            $media = $this->mediaRepository->get($mediaId);
        } catch (OnlineEntryMediaNotFound) {
            return null;
        }

        return $media->advanceRun?->id->equals($run->id) === true && $media->uploadedAtMs === null && $media->abandonedAt === null ? $media : null;
    }
}
