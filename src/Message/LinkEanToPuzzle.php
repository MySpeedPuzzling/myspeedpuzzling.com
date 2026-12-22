<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;

/**
 * A member scanned a code the catalogue does not know and picked the puzzle it
 * belongs to (docs/features/multiscan/README.md §6, linking policy).
 */
readonly final class LinkEanToPuzzle implements SerializedByLock
{
    public function __construct(
        public string $puzzleId,
        public string $playerId,
        public string $ean,
        // The player said the box is not the puzzle (or puzzles) that already carry the code ("Not this puzzle?" in
        // multiscan, docs/features/multiscan/README.md §6): a shared code is proposed to the moderators instead of
        // refused. False = the code belongs to one puzzle only, another one carrying it refuses the link
        public bool $alsoOnOtherPuzzles = false,
        // The player found the puzzle by name after the add form's lookup knew no puzzle with the code
        // (docs/features/barcode-scanner/typed-barcode.md): nothing is ever written at once, also on a puzzle without a
        // code - it may be another edition or the wrong puzzle, so a moderator decides
        public bool $proposeOnly = false,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleRecordVersion::lockKey($this->puzzleId);
    }
}
