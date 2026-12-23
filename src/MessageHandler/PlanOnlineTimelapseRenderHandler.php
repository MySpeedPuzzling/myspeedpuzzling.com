<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineEntryNotFound;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseRun;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * When a run's time-lapse video is made (venue.md §5 "As built: G, pull request 2"): when its last chunk is in, or 3
 * minutes after Done (or the pieces at time-up), or 3 minutes after the round's end - whichever comes first. Due when
 * - the time-lapse is on, the participant still wants it and the run is the round clock's current one (a Reset = another
 *   run, its own video);
 * - no video of the run is ready or being made (a failed one: the claim decides - MAX_ATTEMPTS);
 * - there is at least one verified chunk;
 * - the run is over for this person: their latest finish-type event is a Done or the pieces at time-up, or the round
 *   ended. "Keep puzzling" or an undo after Done = not over: their next Done asks again;
 * - for the last chunk only: nothing of the run is still on its way (else the 3 minutes decide).
 * A chunk that arrives after the video was made is not in it - the video is not made again (venue.md §5).
 * Cheap reads only, on `async`; the video itself is the time-lapse worker's (RenderOnlineTimelapse, transport `timelapse`).
 */
#[AsMessageHandler]
readonly final class PlanOnlineTimelapseRenderHandler
{
    public const int AFTER_DONE_MS = 180_000;

    public function __construct(
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private GetOnlineTimelapseRun $getOnlineTimelapseRun,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PlanOnlineTimelapseRender $message): void
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return;
        }

        try {
            $onlineEntry = $this->onlineEntryRepository->get($message->onlineEntryId);
        } catch (OnlineEntryNotFound) {
            return;
        }

        if ($onlineEntry->entry->participant->wantsOnlineTimelapse() === false) {
            return;
        }

        $round = $onlineEntry->entry->round;
        // A run goes on through the extra time (online-competitions/extra-time.md)
        $clock = RoundClock::fromRound($round, $this->clock->now(), $this->onlineRoundRepository->ofRound($round->id->toString())?->extraMinutes);

        if ($clock->startedAtMs !== $message->runStartedAtMs) {
            return;
        }

        $facts = $this->getOnlineTimelapseRun->facts($message->onlineEntryId, $message->runStartedAtMs);

        if (
            $facts['video'] === OnlineTimelapseVideoStatus::Ready
            || $facts['video'] === OnlineTimelapseVideoStatus::Rendering
            || $facts['verified'] === 0
        ) {
            return;
        }

        $finished = $facts['lastFinish'] === OnlineEventType::FinishButton || $facts['lastFinish'] === OnlineEventType::TimeUpPieces;

        if ($finished === false && $clock->isOverForEverybody() === false) {
            return;
        }

        if ($message->lastChunk && $facts['waiting'] > 0) {
            return;
        }

        $this->messageBus->dispatch(new RenderOnlineTimelapse($message->onlineEntryId, $message->runStartedAtMs));
    }
}
