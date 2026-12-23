<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\PuzzleBoxLock;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;

/**
 * A player says these puzzles come in one box. The handler returns the id of the card they are on - an existing one when
 * somebody pointed to the same box before.
 */
readonly final class SuggestPuzzleBox implements SerializedByLock
{
    /**
     * @param list<string> $puzzleIds
     * @param bool $asModerator A moderator may ask again about what was answered "separate boxes" - a box confirmed later wins
     */
    public function __construct(
        public string $playerId,
        public array $puzzleIds,
        public PuzzleBoxSuggestionSource $source = PuzzleBoxSuggestionSource::Player,
        public bool $asModerator = false,
    ) {
    }

    public function lockKey(): string
    {
        return PuzzleBoxLock::KEY;
    }
}
