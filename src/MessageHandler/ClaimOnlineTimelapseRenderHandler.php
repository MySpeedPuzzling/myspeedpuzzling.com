<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineTimelapseVideo;
use SpeedPuzzling\Web\Exceptions\OnlineEntryNotFound;
use SpeedPuzzling\Web\Message\ClaimOnlineTimelapseRender;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseRun;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineTimelapseRenderJob;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The one place a run's video is taken (venue.md §5): the row of the entry and run, locked - a new one under the unique
 * key (two workers at once: the second insert fails, RenderOnlineTimelapseHandler skips), a failed or stale one again
 * while OnlineTimelapseVideo::MAX_ATTEMPTS allows. Nothing when the video is ready, being made, the time-lapse is off,
 * the participant no longer wants it, or there is not one picture.
 */
#[AsMessageHandler]
readonly final class ClaimOnlineTimelapseRenderHandler
{
    public function __construct(
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineTimelapseVideoRepository $onlineTimelapseVideoRepository,
        private GetOnlineTimelapseRun $getOnlineTimelapseRun,
        private OnlineAdvanceRunRepository $onlineAdvanceRunRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ClaimOnlineTimelapseRender $message): null|OnlineTimelapseRenderJob
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return null;
        }

        try {
            $onlineEntry = $this->onlineEntryRepository->get($message->onlineEntryId);
        } catch (OnlineEntryNotFound) {
            return null;
        }

        // A solve recorded in advance is filmed as the evidence, whatever "Make my time-lapse" says (venue-parts.md §7)
        $advanceRun = $this->onlineAdvanceRunRepository->startedAt($message->onlineEntryId, $message->runStartedAtMs);
        $participant = $onlineEntry->entry->participant;

        if ($advanceRun !== null ? $participant->hasWithdrawnOnlineMediaConsent() : $participant->wantsOnlineTimelapse() === false) {
            return null;
        }

        $now = $this->clock->now();
        $video = $this->onlineTimelapseVideoRepository->ofRunForUpdate($message->onlineEntryId, $message->runStartedAtMs);

        if ($video !== null && $video->mayBeTakenAgain($now) === false) {
            return null;
        }

        $chunks = $this->getOnlineTimelapseRun->chunks($message->onlineEntryId, $message->runStartedAtMs);

        if ($chunks === []) {
            return null;
        }

        // This attempt's own: its work directory and object carry it, only it may record the outcome
        $claimToken = bin2hex(random_bytes(8));

        if ($video === null) {
            $video = new OnlineTimelapseVideo(
                id: Uuid::fromString($message->videoId),
                onlineEntry: $onlineEntry,
                runStartedAtMs: $message->runStartedAtMs,
                claimedAt: $now,
                claimToken: $claimToken,
                advanceRun: $advanceRun,
            );
            $this->onlineTimelapseVideoRepository->save($video);
        } else {
            $video->takeAgain($now, $claimToken);
        }

        assert($video->status === OnlineTimelapseVideoStatus::Rendering);

        $competition = $onlineEntry->entry->round->competition;

        return new OnlineTimelapseRenderJob(
            videoId: $video->id->toString(),
            claimToken: $claimToken,
            objectKey: self::objectKey($onlineEntry, $video),
            runStartedAtMs: $message->runStartedAtMs,
            finishedAtMs: $advanceRun !== null ? $advanceRun->finishedAtMs : $this->finishedAtMs($onlineEntry, $message->runStartedAtMs),
            caption: $competition->name . ' · ' . $onlineEntry->entry->round->name,
            // The logo the event shows (EventLogo: own, series', a publicly visible organization's)
            eventLogo: EventLogo::ofCompetition($competition)?->path,
            chunks: $chunks,
        );
    }

    /**
     * Beside the chunks of the entry's participant: `online/{competition}/{round}/{participant}/{videoId}-{claimToken}.mp4`
     * (every attempt its own object) - account deletion and withdrawal list that prefix
     * (GetParticipantOnlineMedia::objectKeyPrefixes())
     */
    public static function objectKey(OnlineEntry $onlineEntry, OnlineTimelapseVideo $video): string
    {
        return sprintf(
            'online/%s/%s/%s/%s-%s.mp4',
            $onlineEntry->entry->round->competition->id->toString(),
            $onlineEntry->entry->round->id->toString(),
            $onlineEntry->entry->participant->id->toString(),
            $video->id->toString(),
            $video->claimToken,
        );
    }

    /**
     * The official finish when there is one in this run, else the person's latest Done not taken back - null for a
     * time-up or a run without a finish (the video then ends on its last picture's clock)
     */
    private function finishedAtMs(OnlineEntry $onlineEntry, int $runStartedAtMs): null|int
    {
        if ($onlineEntry->confirmedMomentMs !== null && $onlineEntry->confirmedMomentMs >= $runStartedAtMs) {
            return $onlineEntry->confirmedMomentMs;
        }

        $last = $this->getOnlineTimelapseRun->lastFinish($onlineEntry->id->toString(), $runStartedAtMs);

        return $last !== null && $last['type'] === OnlineEventType::FinishButton ? $last['clientMs'] : null;
    }
}
