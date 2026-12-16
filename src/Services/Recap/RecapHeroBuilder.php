<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\RecapHero;
use SpeedPuzzling\Web\Results\RecapHeroFact;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UnfinishedPace;

/**
 * What the result page says first (docs/features/result-page.md "The first screen"). The warmest true thing leads; a
 * place in the lower half is told as the players who took longer, never as a low place, and nothing ever calls a time
 * slow. Anybody but the player gets neutral words and nothing of the player's history.
 *
 * Everything comes from what the page has loaded anyway - no statement of its own.
 */
readonly final class RecapHeroBuilder
{
    public function __construct(
        private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    /**
     * @param array<SolvedPuzzle> $history the player's solo results of the puzzle, oldest first
     */
    public function build(
        SolvedPuzzleDetail $solve,
        null|PlayerRanking $ranking,
        null|RecapPredictionCard $prediction,
        array $history,
        bool $isOwn,
    ): RecapHero {
        [$earlier, $later] = $isOwn ? self::otherTimes($solve, $history) : [[], []];
        $last = $earlier === [] ? null : $earlier[array_key_last($earlier)];
        $personalBest = $solve->time !== null && $earlier !== [] && $solve->time < min([...$earlier, ...$later]);
        $fasterThanLast = $last !== null && $solve->time !== null && $solve->time < $last ? $last - $solve->time : null;

        return new RecapHero(
            say: self::say($solve, $ranking, $personalBest, $fasterThanLast !== null, $earlier !== [], $isOwn),
            facts: $this->facts($solve, $ranking, $prediction, $earlier),
            fasterThanLastTry: $fasterThanLast,
            tries: count($earlier) + 1,
        );
    }

    /**
     * @param array<SolvedPuzzle> $history
     * @return array{list<int>, list<int>} the player's times before this solve and after it (one added with an older date)
     */
    private static function otherTimes(SolvedPuzzleDetail $solve, array $history): array
    {
        $earlier = [];
        $later = [];
        $found = false;

        foreach ($history as $result) {
            if ($result->timeId === $solve->timeId) {
                // A time that still needs verification is compared with nothing
                if ($result->suspicious) {
                    return [[], []];
                }

                $found = true;
            } elseif ($result->time !== null && !$result->suspicious) {
                if ($found) {
                    $later[] = $result->time;
                } else {
                    $earlier[] = $result->time;
                }
            }
        }

        return $found ? [$earlier, $later] : [[], []];
    }

    private static function say(
        SolvedPuzzleDetail $solve,
        null|PlayerRanking $ranking,
        bool $personalBest,
        bool $fasterThanLast,
        bool $isRepeat,
        bool $isOwn,
    ): string {
        return match (true) {
            $solve->piecesPlaced !== null => match (true) {
                !$isOwn => 'other_unfinished',
                $solve->finishedLaterSeconds !== null => 'finished_later',
                default => 'unfinished',
            },
            !$isOwn => 'other',
            $solve->time === null => 'relax',
            $solve->players !== null => self::people($solve) > 2 ? 'team' : 'pair',
            $personalBest => 'personal_best',
            $ranking !== null && $ranking->totalPlayers === 1 && $ranking->time === $solve->time && !$isRepeat => 'first_ever',
            $fasterThanLast => 'faster',
            $isRepeat => 'again',
            $solve->firstAttempt => 'first_try',
            default => 'done',
        };
    }

    /**
     * @param list<int> $earlier
     * @return list<RecapHeroFact>
     */
    private function facts(
        SolvedPuzzleDetail $solve,
        null|PlayerRanking $ranking,
        null|RecapPredictionCard $prediction,
        array $earlier,
    ): array {
        $facts = [];

        if ($solve->piecesPlaced !== null) {
            $facts[] = new RecapHeroFact('pieces_left', ['%count%' => max(0, $solve->piecesCount - $solve->piecesPlaced)]);

            // Placed within the limit: over the limit, never over the later total
            $pace = UnfinishedPace::ppm($solve->piecesPlaced, $solve->timeLimitSeconds, self::people($solve));

            if ($pace !== null) {
                $facts[] = self::pace($pace);
            }

            return $facts;
        }

        if ($solve->time === null || $solve->time <= 0) {
            return [];
        }

        if ($prediction !== null) {
            $facts[] = new RecapHeroFact('prediction', ['%range%' => $prediction->rangeText]);
        } elseif ($earlier !== [] && $solve->time < $earlier[0]) {
            $facts[] = new RecapHeroFact('faster_than_first', ['%time%' => $this->timeFormatter->plainTime($earlier[0] - $solve->time)]);
        }

        // The place is the player's best time on the puzzle: said here only where this solve is that best
        if ($ranking !== null && $ranking->time === $solve->time) {
            $slower = $ranking->slowerPlayers ?? 0;

            $facts[] = match (true) {
                $ranking->totalPlayers === 1 => new RecapHeroFact('first_ever'),
                $ranking->rank * 2 > $ranking->totalPlayers && $slower > 1 => new RecapHeroFact('took_longer', ['%count%' => $slower]),
                $ranking->rank * 2 <= $ranking->totalPlayers => new RecapHeroFact('place', ['%rank%' => $ranking->rank, '%total%' => $ranking->totalPlayers]),
                default => new RecapHeroFact('board', ['%count%' => $ranking->totalPlayers]),
            };
        }

        $facts[] = self::pace((new SolvingTime($solve->time))->calculatePpm($solve->piecesCount, self::people($solve)));

        return array_slice($facts, 0, RecapHero::MAX_FACTS);
    }

    /** `players` are the others of a pair or team: whoever saved the result is not among them */
    private static function people(SolvedPuzzleDetail $solve): int
    {
        return 1 + count($solve->players ?? []);
    }

    /** Per person in a pair or team, as everywhere on the site */
    private static function pace(float $ppm): RecapHeroFact
    {
        return new RecapHeroFact('pace', ['%ppm%' => (string) round($ppm, 1)]);
    }
}
