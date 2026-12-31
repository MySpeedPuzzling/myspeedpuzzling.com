<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Recap;

use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\RecapHero;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UnfinishedPace;

/**
 * What the result page says first (docs/features/result-page.md "The first screen"). The warmest true thing leads and
 * nothing ever calls a time slow. Anybody but the player gets neutral words and nothing of the player's history.
 *
 * Everything comes from what the page has loaded anyway - no statement of its own.
 */
readonly final class RecapHeroBuilder
{
    /**
     * @param array<SolvedPuzzle> $history the player's solo results of the puzzle, oldest first
     */
    public function build(
        SolvedPuzzleDetail $solve,
        null|PlayerRanking $ranking,
        array $history,
        bool $isOwn,
        // The first result this player ever saved
        bool $isNewcomer = false,
        // Just saved from a stopwatch for several people
        bool $saysWhoElse = false,
    ): RecapHero {
        [$earlier, $later] = $isOwn ? self::otherTimes($solve, $history) : [[], []];
        $last = $earlier === [] ? null : $earlier[array_key_last($earlier)];
        $personalBest = $solve->time !== null && $earlier !== [] && $solve->time < min([...$earlier, ...$later]);
        $fasterThanLast = $last !== null && $solve->time !== null && $solve->time < $last ? $last - $solve->time : null;

        return new RecapHero(
            say: self::say($solve, $ranking, $personalBest, $fasterThanLast !== null, $earlier !== [], $isOwn, $isNewcomer),
            ppm: self::pace($solve),
            fasterThanLastTry: $fasterThanLast,
            // Said to be the first one: not counted against the player's own word
            tries: $solve->firstAttempt ? 1 : count($earlier) + 1,
            countsFor: $saysWhoElse ? self::others($solve) : [],
        );
    }

    /**
     * A guest has no profile the result could stand on. Nobody is left out for having blocked the player: the line would tell
     *
     * @return list<Puzzler>
     */
    private static function others(SolvedPuzzleDetail $solve): array
    {
        return array_values(array_filter($solve->players ?? [], static fn (Puzzler $puzzler): bool => $puzzler->playerCode !== null));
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

    /** `players` are the others of a pair or team: whoever saved the result is not among them */
    private static function people(SolvedPuzzleDetail $solve): int
    {
        return 1 + count($solve->players ?? []);
    }

    /** Per person in a pair or team, as everywhere on the site; of an unfinished one what was placed within its limit */
    private static function pace(SolvedPuzzleDetail $solve): null|float
    {
        return match (true) {
            $solve->piecesPlaced !== null => UnfinishedPace::ppm($solve->piecesPlaced, $solve->placedInSeconds(), self::people($solve)),
            $solve->time !== null && $solve->time > 0 => (new SolvingTime($solve->time))->calculatePpm($solve->piecesCount, self::people($solve)),
            default => null,
        };
    }
}
