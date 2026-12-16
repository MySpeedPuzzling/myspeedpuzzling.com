<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\PlayerMonthSoFar;
use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\RecapBoardColumn;
use SpeedPuzzling\Web\Results\RecapGroupPredictionCard;
use SpeedPuzzling\Web\Results\RecapHero;
use SpeedPuzzling\Web\Results\RecapHeroFact;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\RecapTextSet;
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
        null|RecapPredictionCard|RecapGroupPredictionCard $prediction,
        array $history,
        bool $isOwn,
        // The first result this player ever saved
        bool $isNewcomer = false,
    ): RecapHero {
        [$earlier, $later] = $isOwn ? self::otherTimes($solve, $history) : [[], []];
        $last = $earlier === [] ? null : $earlier[array_key_last($earlier)];
        $personalBest = $solve->time !== null && $earlier !== [] && $solve->time < min([...$earlier, ...$later]);
        $fasterThanLast = $last !== null && $solve->time !== null && $solve->time < $last ? $last - $solve->time : null;

        return new RecapHero(
            say: self::say($solve, $ranking, $personalBest, $fasterThanLast !== null, $earlier !== [], $isOwn, $isNewcomer),
            facts: $this->facts($solve, $ranking, $prediction, $earlier, $isNewcomer),
            fasterThanLastTry: $fasterThanLast,
            // Said to be the first one: not counted against the player's own word
            tries: $solve->firstAttempt ? 1 : count($earlier) + 1,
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
        bool $isNewcomer,
    ): string {
        $isPlacedTime = $ranking !== null && $ranking->time === $solve->time && !$isRepeat;

        return match (true) {
            $solve->piecesPlaced !== null => match (true) {
                !$isOwn => 'other_unfinished',
                $solve->finishedLaterSeconds !== null => 'finished_later',
                default => 'unfinished',
            },
            !$isOwn => 'other',
            $isNewcomer => 'first_result',
            $solve->time === null => 'relax',
            $solve->players !== null => self::people($solve) > 2 ? 'team' : 'pair',
            $personalBest => 'personal_best',
            $isPlacedTime && $ranking->totalPlayers === 1 => 'first_ever',
            $isPlacedTime && $ranking->totalPlayers === 2 => 'two_of_you',
            $fasterThanLast => 'faster',
            $isRepeat && !$solve->firstAttempt => 'again',
            // The time that took longest is told by its patience, never by its place
            $isPlacedTime && $ranking->totalPlayers >= RecapFieldBuilder::FROM_PLAYERS && $ranking->rank === $ranking->totalPlayers => 'last',
            // Called the first one beside earlier times: neither a first meeting nor a reunion
            $solve->firstAttempt && !$isRepeat => 'first_try',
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
        null|RecapPredictionCard|RecapGroupPredictionCard $prediction,
        array $earlier,
        bool $isNewcomer,
    ): array {
        $facts = [];

        if ($solve->piecesPlaced !== null) {
            $facts[] = new RecapHeroFact('pieces_left', ['%count%' => max(0, $solve->piecesCount - $solve->piecesPlaced)], [$solve->piecesPlaced, max(1, $solve->piecesCount)]);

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

        $predicted = self::prediction($prediction);

        if ($predicted !== null) {
            $facts[] = $predicted;
        } elseif ($earlier !== [] && $solve->time < $earlier[0]) {
            $facts[] = new RecapHeroFact('faster_than_first', ['%time%' => $this->timeFormatter->plainTime($earlier[0] - $solve->time)], [$earlier[0], $solve->time]);
        }

        // The place is the player's best time on the puzzle: said here only where this solve is that best
        if ($isNewcomer) {
            $facts[] = new RecapHeroFact('newcomer', numbers: [1]);
        } elseif ($ranking !== null && $ranking->time === $solve->time) {
            $slower = $ranking->slowerPlayers ?? 0;
            $crowd = self::crowd($ranking);

            $facts[] = match (true) {
                $ranking->totalPlayers === 1 => new RecapHeroFact('first_ever', numbers: $crowd),
                $ranking->rank * 2 > $ranking->totalPlayers && $slower > 1 => new RecapHeroFact('took_longer', ['%count%' => $slower], $crowd),
                $ranking->rank * 2 <= $ranking->totalPlayers => new RecapHeroFact('place', ['%rank%' => $ranking->rank, '%total%' => $ranking->totalPlayers], $crowd),
                default => new RecapHeroFact('board', ['%count%' => $ranking->totalPlayers], $crowd),
            };
        }

        $facts[] = self::pace((new SolvingTime($solve->time))->calculatePpm($solve->piecesCount, self::people($solve)));

        return array_slice($facts, 0, RecapHero::MAX_FACTS);
    }

    /**
     * A pair, a relax or a repeated solve has little to say about itself: the month it belongs to fills the row
     *
     * @return list<RecapHeroFact>
     */
    public static function monthFacts(PlayerMonthSoFar $month, string $timeId, bool $isNewcomer = false): array
    {
        $facts = [];

        // "5th puzzle" is the month's newest one only
        if ($isNewcomer) {
            // "Puzzle no. 1" says it
        } elseif ($month->newestTimeId === $timeId) {
            $facts[] = new RecapHeroFact('month', ['%count%' => $month->solves], [min($month->solves, 7)]);
        } elseif ($month->solves > 0) {
            $facts[] = new RecapHeroFact('month_solves', ['%count%' => $month->solves], [min($month->solves, 7)]);
        }

        if ($month->pieces > 0) {
            $facts[] = new RecapHeroFact('month_pieces', ['%count%' => $month->pieces]);
        }

        return $facts;
    }

    /**
     * Where the time landed on our prediction, in the words of its bar - no verdict on a result added later, on a rough
     * prediction or on a time that waits for verification
     */
    private static function prediction(null|RecapPredictionCard|RecapGroupPredictionCard $card): null|RecapHeroFact
    {
        $predicted = $card instanceof RecapGroupPredictionCard ? $card->predicted : $card;

        if ($card === null || $predicted === null) {
            return null;
        }

        // As on the bar ("1:50–2:02 h"): the long form breaks in two beside two other facts
        $short = $predicted->bar->range ?? '';
        // Somebody else sees the range only, as on the card below (docs/features/insights: no names without `full`)
        $isPlain = !$card->full || $card instanceof RecapPredictionCard
            && ($card->backDated || ($card->zone === PredictionZone::Wow && $card->textSet !== RecapTextSet::Wow && $card->textSet !== null));

        return new RecapHeroFact(
            $predicted->zone !== null && $predicted->zone->hasName() && !$isPlain ? 'prediction_' . $predicted->zone->value : 'prediction',
            ['%range%' => $short === '' ? $predicted->rangeText : $short],
        );
    }

    /**
     * The board in fourteen columns and which of them is the player's: [own column, players in column 0, 1, …]. Too small
     * for columns: [how many are in front, how many there are], drawn as single people
     *
     * @return list<int>
     */
    private static function crowd(PlayerRanking $ranking): array
    {
        $columns = RecapBoardBuilder::columns($ranking->boardTimes, $ranking->time);
        $own = array_find_key($columns, static fn (RecapBoardColumn $column): bool => $column->hasPlayer);

        return $own === null ? [$ranking->rank - 1, $ranking->totalPlayers] : [$own, ...array_map(static fn (RecapBoardColumn $column): int => $column->players, $columns)];
    }

    /** `players` are the others of a pair or team: whoever saved the result is not among them */
    private static function people(SolvedPuzzleDetail $solve): int
    {
        return 1 + count($solve->players ?? []);
    }

    /** Per person in a pair or team, as everywhere on the site */
    private static function pace(float $ppm): RecapHeroFact
    {
        return new RecapHeroFact('pace', ['%ppm%' => (string) round($ppm, 1)], [round($ppm, 1)]);
    }
}
