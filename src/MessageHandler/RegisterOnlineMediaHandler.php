<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\OnlineEntryAlreadyConfirmed;
use SpeedPuzzling\Web\Exceptions\OnlineEntryEventNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMediaConsentWithdrawn;
use SpeedPuzzling\Web\Exceptions\OnlineMediaPendingLimitReached;
use SpeedPuzzling\Web\Exceptions\OnlineMediaQuotaExceeded;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRefused;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Query\GetOnlineEntryUsage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryResolver;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineStoreBreaker;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An evidence object a participant's phone is about to upload (docs/features/online-competitions/README.md §5.11):
 * its row under the id the controller made, on the participant's online entry in the round (created on the first
 * contact), in the store the circuit breaker picks, under the key
 * `online/{competitionId}/{roundId}/{participantId}/{mediaId}.jpg` (a burst: `.bin`). Answers the media (HandledStamp)
 * - the controller presigns its upload once this is committed. Each presign makes a new row: one whose URL ran out
 * simply never gets uploaded (MarkAbandonedOnlineMediaHandler marks it later).
 *
 * A presign after a failed upload names the media it replaces (`supersededMediaId` = the phone's
 * `previousFailure.mediaId` - it dropped that URL): one of this participant's that was never reported uploaded is marked
 * abandoned now (OnlineEntryMedia::markAbandoned()) - the review says "never arrived", and it no longer counts as
 * pending. Anything else named there (another participant's, an uploaded one, an unknown id) is left alone.
 *
 * Refused (the link is a possibly hostile client): an entry whose result the review confirmed (its evidence is
 * closed - but for the photo and the burst of a Done up to FINISH_EVIDENCE_AFTER_CONFIRMATION_SECONDS after the
 * confirmation, and, after an automatic confirmation, for every picture of the run: the participant may "Keep puzzling"
 * and the next Done needs its pictures; venue.md §4), an entry at its cap of objects or bytes (OnlineEntryQuota), and - for a while - an entry with too many
 * uploads presigned lately that the phone never reported done (uploads waiting for the async check do not count, nor do
 * abandoned ones). Every check comes before any change - a refusal rolls back, but leaves nothing changed in the unit of
 * work either.
 *
 * A time-lapse chunk (`timelapse_chunk`, venue.md §5) has rules of its own: the person's "Make my time-lapse" switch on
 * (CompetitionParticipant::wantsOnlineTimelapse()) in a round that films (`timelapse_off` otherwise), of the round clock's
 * current run and taken within it (`runStartedAtMs`; a Reset starts another time-lapse, the earlier run's leftovers are
 * `timelapse_closed`), and sent until TIMELAPSE_AFTER_END_SECONDS after the round's end - also after the result was
 * confirmed, because the last chunks come after Done. Its own caps (OnlineEntryQuota::MAX_TIMELAPSE_*): it never takes
 * room from the evidence, nor the evidence from it. Key `….mjpeg` - the chunk's JPEGs one after another (MJPEG).
 */
#[AsMessageHandler]
readonly final class RegisterOnlineMediaHandler
{
    public const int FINISH_EVIDENCE_AFTER_CONFIRMATION_SECONDS = 600;
    // Time-lapse chunks are taken until this long after the round's end (venue.md §5): the last chunk leaves a working
    // phone within a minute of Done or the end; the rest is for a phone that was offline - and the render (part G, pull
    // request 2) need not wait longer than this for its pictures
    public const int TIMELAPSE_AFTER_END_SECONDS = 1_800;
    // The photo at time-up is taken a moment after the round's end
    private const int END_PHOTO_SECONDS = 60;

    public function __construct(
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private OnlineEntryResolver $onlineEntryResolver,
        private OnlineEntryMediaRepository $onlineEntryMediaRepository,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private GetOnlineEntryUsage $getOnlineEntryUsage,
        private OnlineStoreBreaker $onlineStoreBreaker,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
    ) {
    }

    /**
     * @throws OnlineRoundNotOnline
     * @throws OnlineParticipantNotEntered
     * @throws OnlineEntryAlreadyConfirmed
     * @throws OnlineMediaConsentWithdrawn
     * @throws OnlineMediaQuotaExceeded
     * @throws OnlineMediaPendingLimitReached
     * @throws OnlineTimelapseRefused
     */
    public function __invoke(RegisterOnlineMedia $message): OnlineEntryMedia
    {
        $participant = $this->competitionParticipantRepository->get($message->participantId);

        // The person took their consent back (media-consent-withdrawal.md) - no photo of this entry is taken any more
        if ($participant->hasWithdrawnOnlineMediaConsent()) {
            throw new OnlineMediaConsentWithdrawn();
        }

        $timelapse = $message->kind === OnlineMediaKind::TimelapseChunk;

        if ($timelapse && $participant->wantsOnlineTimelapse() === false) {
            throw new OnlineTimelapseRefused(OnlineTimelapseRefused::OFF);
        }

        $onlineEntry = $this->onlineEntryResolver->resolve($participant, $message->roundId);
        $now = $this->clock->now();

        if ($timelapse) {
            $this->admitTimelapseChunk($onlineEntry, $message, $now);
        } elseif (
            $onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed
            && $this->isLateFinishEvidence($onlineEntry, $message, $now) === false
            && $this->isOfAnOpenRun($onlineEntry, $message, $now) === false
        ) {
            throw new OnlineEntryAlreadyConfirmed();
        }

        $superseded = $this->supersededMedia($participant, $onlineEntry, $message->supersededMediaId);
        $pendingSince = $now->modify(sprintf('-%d seconds', OnlineEntryQuota::PENDING_MEDIA_WINDOW_SECONDS));
        $usage = $this->getOnlineEntryUsage->media($onlineEntry->id->toString(), $pendingSince, $timelapse);

        // A chunk sent again under a new id is one chunk: its old row goes abandoned below, and an abandoned chunk counts
        // toward neither the chunks nor the bytes - only toward the retries' own cap
        $replaced = $timelapse && self::replacesWaitingChunk($superseded, $onlineEntry->id->toString()) ? $superseded : null;
        $counted = $usage['media'] - ($replaced === null ? 0 : 1);
        $bytes = $usage['bytes'] - ($replaced === null ? 0 : $replaced->declaredBytes);

        if (
            $counted >= ($timelapse ? OnlineEntryQuota::MAX_TIMELAPSE_CHUNKS_PER_ENTRY : OnlineEntryQuota::MAX_MEDIA_PER_ENTRY)
            || ($timelapse && $usage['abandoned'] >= OnlineEntryQuota::MAX_TIMELAPSE_RETRIES_PER_ENTRY)
            || $bytes + $message->bytes > ($timelapse ? OnlineEntryQuota::MAX_TIMELAPSE_BYTES_PER_ENTRY : OnlineEntryQuota::MAX_MEDIA_BYTES_PER_ENTRY)
        ) {
            throw new OnlineMediaQuotaExceeded();
        }

        // The upload this one replaces is pending no more (counted only when it is of the same limits)
        $pending = $usage['pending'] - (self::countsAsPending($superseded, $onlineEntry->id->toString(), $pendingSince, $timelapse) ? 1 : 0);

        if ($pending >= ($timelapse ? OnlineEntryQuota::MAX_PENDING_TIMELAPSE_CHUNKS_PER_ENTRY : OnlineEntryQuota::MAX_PENDING_MEDIA_PER_ENTRY)) {
            throw new OnlineMediaPendingLimitReached();
        }

        $superseded?->markAbandoned($now);

        $mediaId = Uuid::fromString($message->mediaId);

        $objectKey = sprintf(
            'online/%s/%s/%s/%s.%s',
            $participant->competition->id->toString(),
            $onlineEntry->entry->round->id->toString(),
            $participant->id->toString(),
            $mediaId->toString(),
            match (true) {
                $timelapse => 'mjpeg',
                $message->contentType === 'image/jpeg' => 'jpg',
                default => 'bin',
            },
        );

        $media = new OnlineEntryMedia(
            id: $mediaId,
            onlineEntry: $onlineEntry,
            kind: $message->kind,
            takenMs: $message->takenMs,
            // A chunk only ever into the own bucket (on only while it is configured - OnlineTimelapseSettings), never the
            // site's or the second store; evidence wherever the breaker sends it
            store: $timelapse ? OnlineMediaStore::Dedicated : $this->onlineStoreBreaker->storeForNewUpload(),
            objectKey: $objectKey,
            contentType: $message->contentType,
            declaredBytes: $message->bytes,
            createdAt: $now,
            relatedEventId: $message->relatedEventId === null ? null : Uuid::fromString($message->relatedEventId),
            runStartedAtMs: $timelapse ? $message->runStartedAtMs : null,
        );

        $this->onlineEntryMediaRepository->save($media);

        return $media;
    }

    /**
     * The photo or the burst of a Done, up to FINISH_EVIDENCE_AFTER_CONFIRMATION_SECONDS after the result was confirmed
     * (docs/features/online-competitions/venue.md §4): with two devices the camera phone hears of a Done made on the other
     * device up to ~15 s late and takes them from its buffer then - the automatic confirmation comes 30 s after the tap,
     * and a phone on bad Wi-Fi sends later still. Only for a Finished tap of this entry - or one not stored yet: the photo is
     * asked for in the same moment as the tap is sent, and may get here first.
     */
    private function isLateFinishEvidence(OnlineEntry $onlineEntry, RegisterOnlineMedia $message, DateTimeImmutable $now): bool
    {
        if (
            !in_array($message->kind, [OnlineMediaKind::Button, OnlineMediaKind::Burst], true)
            || $message->relatedEventId === null
            || $onlineEntry->reviewedAt === null
            || $onlineEntry->reviewedAt < $now->modify(sprintf('-%d seconds', self::FINISH_EVIDENCE_AFTER_CONFIRMATION_SECONDS))
        ) {
            return false;
        }

        try {
            $tap = $this->onlineEntryEventRepository->get($message->relatedEventId);
        } catch (OnlineEntryEventNotFound) {
            return true;
        }

        return $tap->type === OnlineEventType::FinishButton && $tap->onlineEntry->id->equals($onlineEntry->id);
    }

    /**
     * A picture of the run whose result was recorded automatically: the run goes on until the round ends ("Not complete?
     * Keep puzzling"), and its last pictures may come a little later. A result a person confirmed closes the evidence -
     * until a host removes it: the puzzler may go on and finish again, and the host needs that finish's pictures. With
     * extra time the run goes on until the extra time ends (online-competitions/extra-time.md).
     */
    private function isOfAnOpenRun(OnlineEntry $onlineEntry, RegisterOnlineMedia $message, DateTimeImmutable $now): bool
    {
        $round = $onlineEntry->entry->round;
        $clock = RoundClock::fromRound($round, $now, $this->onlineRoundRepository->ofRound($round->id->toString())?->extraMinutes);

        $officialEntry = OnlineResultConfirmation::entryOf($onlineEntry->entry);
        $removed = $officialEntry->officialResult()->isNone() && $officialEntry->resultEnteredBy !== null;

        $endsAtMs = $clock->finalEndsAtMs();

        if (($onlineEntry->autoConfirmedAt === null && $removed === false) || $clock->startedAtMs === null || $endsAtMs === null) {
            return false;
        }

        return $message->takenMs >= $clock->startedAtMs
            && $message->takenMs <= $endsAtMs + self::END_PHOTO_SECONDS * 1000
            && RoundClock::milliseconds($now) <= $endsAtMs + self::FINISH_EVIDENCE_AFTER_CONFIRMATION_SECONDS * 1000;
    }

    /**
     * The participant's own media the phone gave up - not reported uploaded, not marked before. A pair's/team's media are
     * the team's online entry's, whichever member's phone made them (join-link.md §3.3)
     */
    private function supersededMedia(CompetitionParticipant $participant, OnlineEntry $onlineEntry, null|string $mediaId): null|OnlineEntryMedia
    {
        if ($mediaId === null) {
            return null;
        }

        try {
            $media = $this->onlineEntryMediaRepository->get($mediaId);
        } catch (OnlineEntryMediaNotFound) {
            return null;
        }

        if (
            ($media->onlineEntry->entry->participant->id->equals($participant->id) === false && $media->onlineEntry->id->equals($onlineEntry->id) === false)
            || $media->uploadedAtMs !== null
            || $media->abandonedAt !== null
        ) {
            return null;
        }

        return $media;
    }

    /**
     * Counted by GetOnlineEntryUsage::media() as pending: of this entry and the same limits, not uploaded, not abandoned,
     * made in the window
     */
    private static function replacesWaitingChunk(null|OnlineEntryMedia $media, string $onlineEntryId): bool
    {
        return $media !== null
            && $media->onlineEntry->id->toString() === $onlineEntryId
            && $media->kind === OnlineMediaKind::TimelapseChunk
            && $media->abandonedAt === null;
    }

    private static function countsAsPending(null|OnlineEntryMedia $media, string $onlineEntryId, DateTimeImmutable $pendingSince, bool $timelapse): bool
    {
        return $media !== null
            && $media->onlineEntry->id->toString() === $onlineEntryId
            && ($media->kind === OnlineMediaKind::TimelapseChunk) === $timelapse
            && $media->createdAt > $pendingSince;
    }

    /**
     * A time-lapse chunk: a round that films, the round clock's current run, taken within it, sent before the cutoff - a
     * confirmed result does not close it (the last chunks come after Done)
     *
     * @throws OnlineTimelapseRefused
     */
    private function admitTimelapseChunk(OnlineEntry $onlineEntry, RegisterOnlineMedia $message, DateTimeImmutable $now): void
    {
        $round = $onlineEntry->entry->round;

        // The time-lapse not offered at all (ONLINE_TIMELAPSE), or a round that does not film
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        if (
            $this->onlineTimelapseSettings->isOn() === false
            || $onlineRound?->cameraMode !== OnlineCameraMode::Required
        ) {
            throw new OnlineTimelapseRefused(OnlineTimelapseRefused::OFF);
        }

        // Until the extra time's end where the round has some (online-competitions/extra-time.md)
        $clock = RoundClock::fromRound($round, $now, $onlineRound->extraMinutes);
        $endsAtMs = $clock->finalEndsAtMs();

        if (
            $clock->startedAtMs === null
            || $endsAtMs === null
            || $clock->status === RoundClock::SCHEDULED
            || $message->runStartedAtMs !== $clock->startedAtMs
            || $message->takenMs < $clock->startedAtMs
            || $message->takenMs > $endsAtMs + self::END_PHOTO_SECONDS * 1000
            || RoundClock::milliseconds($now) > $endsAtMs + self::TIMELAPSE_AFTER_END_SECONDS * 1000
        ) {
            throw new OnlineTimelapseRefused(OnlineTimelapseRefused::CLOSED);
        }
    }
}
