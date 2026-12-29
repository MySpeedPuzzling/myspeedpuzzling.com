<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What waits for a moderator about a puzzle's box (GetPuzzleBoxSuggestions::waitingWith()), without who said it.
 */
readonly final class WaitingPuzzleBox
{
    /**
     * @param list<string> $puzzleIds As they are now, the asked one among them - hidden ones too: whoever shows them leaves those out
     */
    public function __construct(
        public string $suggestionId,
        public array $puzzleIds,
        public bool $saidByReader,
    ) {
    }
}
