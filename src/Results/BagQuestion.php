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
     * @param list<PuzzleBag> $bags The bags the catalogue has, in order
     * @param list<string> $solvedIds Which of them the player has a result on
     * @param null|string $chosen The id of a bag, or NEW_BAG
     * @param array<string, string> $problems Field => translation key, of a refused save
     */
    public function __construct(
        public string $wholeId,
        public string $wholeName,
        public int $wholePieces,
        public array $bags = [],
        public array $solvedIds = [],
        public bool $wholeSolved = false,
        public null|int $secondsTogether = null,
        public null|string $answer = null,
        public null|string $chosen = null,
        public string $typedLabel = '',
        public string $typedPieces = '',
        public array $problems = [],
    ) {
    }

    /**
     * @param array<string, string> $problems
     */
    public function answered(null|string $answer, null|string $chosen = null, string $typedLabel = '', string $typedPieces = '', array $problems = []): self
    {
        return new self(
            $this->wholeId,
            $this->wholeName,
            $this->wholePieces,
            $this->bags,
            $this->solvedIds,
            $this->wholeSolved,
            $this->secondsTogether,
            $answer,
            $chosen,
            $typedLabel,
            $typedPieces,
            $problems,
        );
    }

    /**
     * How many bags there are. Known only when the pieces of the known ones add up to the whole - null also when a bag is in
     * the catalogue twice
     */
    public function inside(): null|int
    {
        $pieces = array_sum(array_map(static fn (PuzzleBag $bag): int => $bag->piecesCount, $this->bags));

        return count($this->bags) > 1 && $pieces === $this->wholePieces ? count($this->bags) : null;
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
        return $this->inside() !== null && $this->solved() >= $this->inside();
    }

    /**
     * Pieces of every bag, null while the known ones differ or there are none
     */
    public function bagPieces(): null|int
    {
        $pieces = array_values(array_unique(array_map(static fn (PuzzleBag $bag): int => $bag->piecesCount, $this->bags)));

        return count($pieces) === 1 ? $pieces[0] : null;
    }

    public function bag(null|string $puzzleId): null|PuzzleBag
    {
        return array_find($this->bags, static fn (PuzzleBag $bag): bool => $bag->puzzleId === $puzzleId);
    }

    /**
     * The bag that was picked, null for the whole, a new one or no answer yet
     */
    public function chosenBag(): null|PuzzleBag
    {
        return $this->answer === self::BAG ? $this->bag($this->chosen) : null;
    }

    /**
     * Nobody added a bag yet, so there is none to pick
     */
    public function asksForNewBag(): bool
    {
        return $this->bags === [] || $this->chosen === self::NEW_BAG;
    }
}
