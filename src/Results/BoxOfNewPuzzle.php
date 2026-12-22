<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The linked box a waiting puzzle is said to come in - every other puzzle of the card is in it already.
 */
readonly final class BoxOfNewPuzzle
{
    /**
     * @param list<string> $shownPuzzleIds
     */
    public function __construct(
        public string $suggestionId,
        public PuzzleBoxEditor $box,
        public array $shownPuzzleIds,
    ) {
    }
}
