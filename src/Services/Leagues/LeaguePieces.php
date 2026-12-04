<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * The pieces a league round cell scores with - the same rule as event standings (GetStandingResults, pinned by
 * LeaguePiecesParityTest): a `pick` entry with all K puzzles chosen = its chosen puzzles, else the round's K biggest;
 * every other round = all its puzzles. A missed week under `time_limit` (plan §3.2.6) = the no-show pieces: the round's
 * pieces, a `pick` round's K largest - a team that stayed home is never better off than one that sat down.
 */
final class LeaguePieces
{
    /**
     * @param array<string, int> $piecesByRoundPuzzle round puzzle id => pieces
     */
    public static function ofEntry(string $puzzleFormat, null|int $puzzlesToSolve, null|int $piecesTotal, array $piecesByRoundPuzzle, null|RoundEntryPuzzles $puzzles): null|int
    {
        if ($puzzleFormat !== RoundPuzzleFormat::Pick->value || $puzzlesToSolve === null) {
            return $piecesTotal;
        }

        return $puzzles !== null && count($puzzles->items) === $puzzlesToSolve
            ? $puzzles->piecesCount($piecesByRoundPuzzle)
            : RoundEntryPuzzles::roundPiecesBound($puzzlesToSolve, $piecesByRoundPuzzle);
    }

    /**
     * @param array<string, int> $piecesByRoundPuzzle
     */
    public static function noShow(string $puzzleFormat, null|int $puzzlesToSolve, null|int $piecesTotal, array $piecesByRoundPuzzle): null|int
    {
        if ($puzzleFormat !== RoundPuzzleFormat::Pick->value || $puzzlesToSolve === null || $piecesByRoundPuzzle === []) {
            return $piecesTotal;
        }

        return RoundEntryPuzzles::roundPiecesBound($puzzlesToSolve, $piecesByRoundPuzzle);
    }
}
