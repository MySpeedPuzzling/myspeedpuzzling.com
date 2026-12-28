<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\KarmaKind;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;

/**
 * One line of "What did I get my karma for?" (docs/features/karma.md) - worth 1 unless it is a puzzle that turned out
 * to be a copy of one added earlier.
 */
readonly final class KarmaItem
{
    public function __construct(
        public KarmaKind $kind,
        public null|DateTimeImmutable $at,
        /** The puzzle it is about now (a merge moves it) - null when the puzzle is gone, and for a box (it is several) */
        public null|string $puzzleId,
        /** Or the name of the box, or of the puzzles in separate boxes */
        public null|string $puzzleName,
        /** What a moderator decided (null for a kind that says it by itself) */
        public null|PuzzleModerationAction $action,
        public null|int $piecesCount = null,
        public null|string $brandName = null,
    ) {
    }

    public function counts(): bool
    {
        return $this->kind->counts();
    }
}
