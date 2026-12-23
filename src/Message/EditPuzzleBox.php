<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * A moderator changes a box: its name, barcodes, how many are inside, and which puzzles are in it - one left out leaves
 * the box and nothing else happens to it.
 */
readonly final class EditPuzzleBox implements SerializedByLock
{
    /**
     * @param list<PuzzleBoxPlace> $places All of them, in the order of the box
     * @param list<null|string> $eans
     * @param null|list<string> $shownPuzzleIds What the moderator had in front of them, ticked or not - null = not from a page
     */
    public function __construct(
        public string $boxId,
        public string $moderatorId,
        public string $name,
        public array $places,
        public int $puzzlesCount,
        public array $eans,
        public null|array $shownPuzzleIds = null,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
