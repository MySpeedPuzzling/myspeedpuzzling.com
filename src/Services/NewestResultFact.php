<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetEarlierTimes;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Results\ResultFact;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PiecesRange;

/**
 * The one line under the newest result of the own profile (docs/features/player-profile.md) - at most one, the rarest first,
 * and no line rather than a filler:
 *
 *  1. a round number of results
 *  2. the fastest so far at this size, from the third time there
 *  3. faster than the first time on the same puzzle, else than the last time
 *
 * A pair or a team is compared with its own results only. Nothing about a time that waits for verification, nor about an
 * old solve that was only added now: "fastest so far" would be about another day.
 */
readonly final class NewestResultFact
{
    private const array ROUND_NUMBERS = [100, 250, 500];
    private const int ROUND_FROM_THERE = 500;
    private const int EARLIER_TIMES_AT_SIZE = 2;

    public function __construct(
        private GetEarlierTimes $getEarlierTimes,
        private PredictionWindowFormatter $formatter,
    ) {
    }

    /**
     * @param int $results how many results the player has, this one included
     */
    public function of(string $playerId, RecentActivityItem $newest, int $results): null|ResultFact
    {
        if ($newest->suspicious || $newest->datePrecision !== DatePrecision::Day || $newest->isAddedLater()) {
            return null;
        }

        if (in_array($results, self::ROUND_NUMBERS, true) || ($results > max(self::ROUND_NUMBERS) && $results % self::ROUND_FROM_THERE === 0)) {
            return new ResultFact('player_results.fact.number', ['%number%' => $results]);
        }

        if ($newest->time === null || ($newest->players !== null && $newest->teamId === null)) {
            return null;
        }

        $earlier = $this->getEarlierTimes->thanResult($playerId, $newest);

        if ($earlier->fastestAtSize !== null && $earlier->timesAtSize >= self::EARLIER_TIMES_AT_SIZE && $newest->time < $earlier->fastestAtSize) {
            return new ResultFact(
                'player_results.fact.' . match (count($newest->players ?? [])) {
                    0 => 'best',
                    2 => 'best_pair',
                    default => 'best_team',
                },
                ['%pieces%' => PiecesRange::classOf($newest->piecesCount)],
            );
        }

        foreach (['faster_than_first' => $earlier->first, 'faster_than_last' => $earlier->last] as $fact => $seconds) {
            if ($seconds !== null && $newest->time < $seconds) {
                return new ResultFact('player_results.fact.' . $fact, ['%time%' => $this->formatter->margin($seconds - $newest->time)]);
            }
        }

        return null;
    }
}
