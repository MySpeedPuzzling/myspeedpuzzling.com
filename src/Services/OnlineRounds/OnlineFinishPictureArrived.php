<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A picture of a camera round that confirms by itself is in its store (VerifyOnlineMediaHandler): when it shows a Done
 * that had to wait for one (OnlineFinishPictures, docs/features/online-competitions/venue.md §4) - a slow connection, a
 * phone that was offline - the automatic confirmation looks again, after the commit.
 *
 * Asked for every picture, so it stops early: the confirmation takes the event's participants lock. Nothing is queued
 * without a Done the picture may show, for a Done already confirmed (or decided by a person), or while that Done's own
 * confirmation is still to come (it was queued with a delay when the tap arrived and will see this picture).
 */
readonly final class OnlineFinishPictureArrived
{
    // The tap's own confirmation may run in the very moment this picture is stored - close to it, look again
    private const int MARGIN_MS = 5_000;

    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function lookAgain(OnlineEntryMedia $media): void
    {
        $relatedEventId = $media->relatedEventId?->toString();
        $onlineEntry = $media->onlineEntry;
        $round = $onlineEntry->entry->round;
        $onlineRound = match ($media->kind) {
            OnlineMediaKind::Periodic => $this->onlineRoundRepository->ofRound($round->id->toString()),
            OnlineMediaKind::Button, OnlineMediaKind::Burst => $relatedEventId === null ? null : $this->onlineRoundRepository->ofRound($round->id->toString()),
            default => null,
        };
        $confirmed = $onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed;

        if (
            $onlineRound === null
            || $onlineRound->confirmsAutomatically() === false
            || $onlineRound->cameraMode !== OnlineCameraMode::Required
            || ($confirmed && $onlineEntry->autoConfirmedAt === null)
        ) {
            return;
        }

        $tap = $this->onlineEntryEventRepository->finishTapOfPicture(
            $onlineEntry->id->toString(),
            $media->takenMs,
            $media->kind === OnlineMediaKind::Periodic ? null : $relatedEventId,
        );

        if (
            $tap === null
            || ($confirmed && $onlineEntry->confirmedMomentMs !== null && $tap['momentMs'] <= $onlineEntry->confirmedMomentMs)
            || RoundClock::milliseconds($this->clock->now()) < $tap['receivedAtMs'] + OnlineAutoConfirmTiming::DELAY_MS - self::MARGIN_MS
        ) {
            return;
        }

        $this->messageBus->dispatch(
            new AutoConfirmOnlineFinish($round->competition->id->toString(), $round->id->toString(), $onlineEntry->entry->participant->id->toString()),
            [new DispatchAfterCurrentBusStamp()],
        );
    }
}
