<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\CancelRoundStart;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Results\TimeProposalsSuperseded;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The round stopwatch's actions for API v1 - the very messages the website's stopwatch controls dispatch
 * (AbstractRoundStopwatchController::act()), followed by the same pushes after the commit: the public stopwatch topic,
 * the time proposals a reset superseded, and the reveal push after a start that revealed puzzles. Kept apart from the
 * controller on purpose (the controller stays as it is); a change to what act() tells the open pages after a dispatch
 * belongs here too.
 */
readonly final class ApiRoundStopwatchActions
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private RoundStopwatchLiveUpdates $liveUpdates,
        private OfficialResultsLiveUpdates $officialResultsLiveUpdates,
    ) {
    }

    /**
     * @throws RoundStopwatchRefused nothing changed
     */
    public function dispatch(StartRoundStopwatch|ScheduleRoundStart|CancelRoundStart|StopRoundStopwatch|ResetRoundStopwatch $message): void
    {
        $this->liveUpdates->clockWillMove($message->roundId);
        $envelope = $this->messageBus->dispatch($message);

        // After the commit - a rolled back write never reaches a page
        $this->liveUpdates->stopwatchChanged($message->roundId);

        $handled = $envelope->last(HandledStamp::class)?->getResult();

        if ($handled instanceof TimeProposalsSuperseded) {
            $this->officialResultsLiveUpdates->proposalsChanged($message->roundId, $handled->proposalIds);
        }

        if (($message instanceof StartRoundStopwatch || $message instanceof ScheduleRoundStart) && $message->revealPuzzles) {
            $this->officialResultsLiveUpdates->puzzlesRevealed($message->roundId);
        }
    }
}
