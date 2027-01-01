<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "What did you solve?" on a puzzle that comes in bags: the whole of it, or one bag, which is a puzzle of its own
 * (docs/features/bag-question.md). Also how far the player is with the bags, on the page after a saved one.
 */
readonly final class BagQuestion
{
    public const string WHOLE = 'whole';
    public const string BAG = 'bag';
    public const string NEW_BAG = 'new';

    /**
     * @param list<PuzzleInBox> $bags The bags the catalogue has, in order
     * @param list<string> $solvedIds Which of them the player has a result on
     * @param int $inside How many bags the puzzle has, also those nobody added yet
     * @param null|int $bagPieces Pieces of every bag, null while the known ones differ or there are none
     */
    public function __construct(
        public string $wholeName,
        public int $wholePieces,
        public array $bags,
        public array $solvedIds,
        public int $inside,
        public bool $wholeSolved = false,
        public null|int $bagPieces = null,
        public null|string $answer = null,
        public null|string $chosen = null,
        public bool $photoMissing = false,
        public null|int $secondsTogether = null,
        public null|string $boxId = null,
    ) {
    }

    public function isSolved(string $puzzleId): bool
    {
        return in_array($puzzleId, $this->solvedIds, true);
    }

    public function solved(): int
    {
        return count($this->solvedIds);
    }

    public function allSolved(): bool
    {
        return $this->inside > 1 && $this->solved() >= $this->inside;
    }

    /**
     * The bag that was picked, null for the whole, a new one or no answer yet
     */
    public function chosenBag(): null|PuzzleInBox
    {
        foreach ($this->bags as $bag) {
            if ($this->answer === self::BAG && $bag->puzzleId === $this->chosen) {
                return $bag;
            }
        }

        return null;
    }

    /**
     * Nobody added a bag yet, so there is none to pick
     */
    public function asksForNewBag(): bool
    {
        return $this->bags === [] || $this->chosen === self::NEW_BAG;
    }
}
