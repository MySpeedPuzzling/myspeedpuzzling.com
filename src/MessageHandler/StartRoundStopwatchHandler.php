<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Services\RoundStopwatchReveal;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Starts the round's stopwatch now, or resumes a stopped one (CompetitionRound::startStopwatch()) - in person only: a
 * round with online timing that ended is refused (RoundStopwatchRefusal::EndedUseReset, a Reset runs it again).
 * Publishes nothing: the controller tells the open pages once the dispatch returned, after the commit
 * (RoundStopwatchLiveUpdates).
 *
 * The website never starts a round with online timing this way - the phones need a countdown to hear of the start
 * (StartRoundStopwatchController); API v1 may (docs/features/online-competitions/start-precision.md).
 *
 * "Reveal the puzzles" ticked (StartRoundStopwatch::$revealPuzzles): the round's puzzles waiting for the stopwatch
 * start come out at this moment (the resume moment for a paused clock) - only for the list the organiser confirmed,
 * never for a start that changes nothing (already running). Unticked: nothing is revealed (RoundStopwatchReveal).
 * With the round's stopwatch reveal delay they come out that many minutes after this moment (a stop, pause or reset
 * before then takes the reveal back).
 */
#[AsMessageHandler]
readonly final class StartRoundStopwatchHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private RoundStopwatchReveal $roundStopwatchReveal,
        // Always wired by the container; null only where a test builds the handler by hand for its clock alone
        private null|OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet = null,
    ) {
    }

    /**
     * @throws RoundStopwatchRefused
     */
    public function __invoke(StartRoundStopwatch $message): void
    {
        // First - it clears the entity manager when it locks
        $withReveal = $this->roundStopwatchReveal->lockIfNeeded($message->roundId, $message->revealPuzzles);
        // After the lock - a wait for it never leaves the action at a moment already past
        $now = $this->clock->now();
        $round = $this->competitionRoundRepository->get($message->roundId);
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());
        $onlineTiming = $onlineRound !== null;

        if ($withReveal === false) {
            $round->startStopwatch($now, onlineTiming: $onlineTiming, clickedAt: $message->clickedAt);
            $this->planAutoConfirmation($onlineRound, $now);

            return;
        }

        // A second "Start" from a stale page changes nothing - and reveals nothing either
        if ($round->stopwatchStatusAt($now) === RoundStopwatchStatus::RUNNING) {
            return;
        }

        // Every check before anything changes
        if ($message->revealPuzzles) {
            $this->roundStopwatchReveal->checkConfirmed($round, $now, $message->revealListHash);
        }

        $round->startStopwatch($now, onlineTiming: $onlineTiming, clickedAt: $message->clickedAt);

        $changed = $this->roundStopwatchReveal->withdrawFuture($round, $now);

        if ($message->revealPuzzles) {
            // On the whole second the stopwatch keeps
            $changed += $this->roundStopwatchReveal->revealAt($round, $now->setTimestamp($now->getTimestamp()));
        }

        $this->roundStopwatchReveal->resync($changed);
        $this->planAutoConfirmation($onlineRound, $now);
    }

    /**
     * Automatic confirmation: the round's end at its time limit (join-link.md §3.2)
     */
    private function planAutoConfirmation(null|OnlineRound $onlineRound, \DateTimeImmutable $now): void
    {
        if ($onlineRound !== null) {
            $this->onlineRoundEndSafetyNet?->plan($onlineRound, $now);
        }
    }
}
