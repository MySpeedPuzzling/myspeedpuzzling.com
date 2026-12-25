<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\UnfinishedResults;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Value\UnfinishedResult;

/**
 * A round's time limit is the same for everyone in it (Jan, 2026-11-30): when it is set or changed, the unfinished
 * results linked to the round follow it - their time limit (their PPM) and, without a later total, their time spent
 * (docs/features/competitions-management/unfinished-results-plan.md, "PPM from the time limit"). Loaded and changed
 * through the entity, one by one - a round has a handful of them.
 *
 * A result the new limit does not fit (its later total is now within the limit) keeps what it had - logged, never
 * refused: the organiser's edit is theirs to make. A limit removed leaves every result as it was recorded.
 *
 * A result that kept going into the round's extra time keeps how long it solved (kept_going_seconds, its PPM) - only
 * its limit follows; a new limit at or past that time makes it an ordinary unfinished result under the new limit
 * (docs/features/online-competitions/extra-time.md "As built: the profile keeps the time kept going").
 */
readonly final class UnfinishedResultsFollowRoundLimit
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many results changed
     */
    public function follow(CompetitionRound $round): int
    {
        if ($round->minutesLimit === null) {
            return 0;
        }

        $changed = 0;

        foreach ($this->puzzleSolvingTimeRepository->findUnfinishedOfRound($round) as $time) {
            // Read from the database, but an entity already loaded keeps its unsaved changes (the results import turns a
            // team finished in the same unit of work) - only what is unfinished now follows
            if ($time->piecesPlaced === null || $time->secondsToSolve !== null) {
                continue;
            }

            try {
                $underNewLimit = UnfinishedResult::fromInput(
                    piecesPlaced: $time->piecesPlaced,
                    totalSeconds: $time->finishedLaterSeconds,
                    puzzlePiecesCount: $time->puzzle->piecesCount,
                    roundMinutesLimit: $round->minutesLimit,
                    // Its own time in the extra time stays - dropped only when the new limit reaches it
                    keptGoingSeconds: $time->keptGoingSeconds,
                );
            } catch (UnfinishedResultNeedsTimeLimit | InvalidPiecesPlaced | UnfinishedTotalTimeWithinLimit $exception) {
                $this->logger->info('An unfinished result keeps its time limit - the round\'s new limit does not fit it.', [
                    'time_id' => $time->id->toString(),
                    'round_id' => $round->id->toString(),
                    'minutes_limit' => $round->minutesLimit,
                    'exception' => $exception,
                ]);

                continue;
            }

            if ($time->followRoundTimeLimit($underNewLimit)) {
                $changed++;
            }
        }

        return $changed;
    }
}
