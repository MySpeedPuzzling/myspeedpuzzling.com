<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\NotificationType;

/**
 * What came of a "Same box" suggestion, for the bell and the push: the box as it is when the line is read, else one of the
 * puzzles. What a competition keeps secret by then (a picture too) has no name here, it is only counted.
 */
readonly final class BoxSuggestionNews
{
    /**
     * @param null|string $boxId Null also when its page shows nothing - undone, or its puzzles are secret by now
     * @param null|string $puzzleId The first one of the card that may be named
     * @param int $puzzlesCount All of the card
     */
    public function __construct(
        public null|string $boxId,
        public null|string $boxName,
        public bool $someLeftOut,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public int $puzzlesCount,
    ) {
    }

    public static function fromJson(string $json): self
    {
        /** @var array{boxId: null|string, boxName: null|string, someLeftOut: bool, puzzleId: null|string, puzzleName: null|string, puzzlesCount: int} $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new self($data['boxId'], $data['boxName'], $data['someLeftOut'], $data['puzzleId'], $data['puzzleName'], $data['puzzlesCount']);
    }

    /**
     * @return 'approved'|'approved_with_changes'|'separate'|'same_puzzle'|'closed' Of notifications.puzzle_box_suggestion.*
     */
    public function outcome(null|NotificationType $type): string
    {
        return match ($type) {
            NotificationType::PuzzleBoxSuggestionSeparate => 'separate',
            NotificationType::PuzzleBoxSuggestionSamePuzzle => 'same_puzzle',
            NotificationType::PuzzleBoxSuggestionClosed => 'closed',
            default => $this->someLeftOut ? 'approved_with_changes' : 'approved',
        };
    }

    /**
     * How many puzzles stand behind the named one - none next to the name of the box.
     */
    public function morePuzzles(): int
    {
        return $this->boxId === null && $this->puzzleId !== null ? max(0, $this->puzzlesCount - 1) : 0;
    }
}
