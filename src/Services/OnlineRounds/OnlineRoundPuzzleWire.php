<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Results\OnlineRoundPuzzleNow;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The round's one puzzle as every page shows it (join-link.md §3.5, "As built: the piece count of a hidden puzzle"): the
 * participant's state (OnlineRoundState `round.puzzle` / `round.puzzleReveal`) and the public watch page
 * (OnlineWatchPuzzleController) give the same two keys, built here - so a spectator never sees more of a secret puzzle
 * than a puzzler, and both pages paint it with the one card (assets/online/round_puzzle.js).
 *
 * Only what OnlineRoundPuzzle decided is shown; never the pieces question's `piecesTotal` (a participant's alone).
 */
final class OnlineRoundPuzzleWire
{
    /**
     * The card's `round` as the pages without a participant read it - the watch page (`…/watch/puzzle`) and the hosts'
     * stage tab (`online_stage_state` `puzzle`, StageHostView): the same keys as the participant's state
     *
     * @return array{puzzle: null|array{name: string, brand: null|string, pieces: int, imageUrl: null|string}, puzzleReveal: null|array{held: string, atMs: null|int, atGo: bool, pieces: null|int}, startedAtMs: null|int}
     */
    public static function card(CompetitionRound $round, OnlineRoundPuzzleNow $puzzle, null|int $startedAtMs): array
    {
        return [
            'puzzle' => self::puzzle($puzzle),
            'puzzleReveal' => self::reveal($round, $puzzle, $startedAtMs),
            'startedAtMs' => $startedAtMs,
        ];
    }

    /**
     * @return null|array{name: string, brand: null|string, pieces: int, imageUrl: null|string}
     */
    public static function puzzle(OnlineRoundPuzzleNow $puzzle): null|array
    {
        return $puzzle->puzzle;
    }

    /**
     * What a reveal still keeps back: `held` `name` (hidden entirely) or `image` (picture only), `atMs` the next moment
     * something comes out (null: not known - a manual reveal, a stopwatch reveal before its start), `atGo` whether it comes
     * out at the round's start, `pieces` the piece count of a puzzle hidden entirely (null otherwise); null when nothing is
     * held back
     *
     * @return null|array{held: string, atMs: null|int, atGo: bool, pieces: null|int}
     */
    public static function reveal(CompetitionRound $round, OnlineRoundPuzzleNow $puzzle, null|int $startedAtMs): null|array
    {
        if ($puzzle->heldBack === null) {
            return null;
        }

        // The round's one row (OnlineRoundPuzzle saw exactly one): how the organiser reveals it - no secret in that
        $roundPuzzle = $round->roundPuzzles->first();
        $atStopwatchStart = $roundPuzzle !== false
            && $roundPuzzle->hideUntilRoundStarts
            && $roundPuzzle->revealMode === RoundPuzzleReveal::Stopwatch;

        $atMs = $puzzle->revealsAtMs;

        return [
            'held' => $puzzle->heldBack,
            'atMs' => $atMs,
            // At the start: a moment that is the start, or a stopwatch reveal before any start - a start without "Reveal the
            // puzzles" reveals nothing, so a stopwatch reveal without a moment once started waits for the organiser
            'atGo' => $atMs !== null ? $atMs === $startedAtMs : $atStopwatchStart && $startedAtMs === null,
            // Hidden entirely: its piece count, the one thing of it a page shows ("Secret puzzle · 500 pieces")
            'pieces' => $puzzle->hiddenPieces,
        ];
    }
}
