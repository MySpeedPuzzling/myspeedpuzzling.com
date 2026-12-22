<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a favorite's collection page offers the viewer to borrow (ResolveBorrowableFromOwner), per puzzle: the open ask
 * they already have at this owner, or that they may ask.
 */
final readonly class BorrowableFromOwner
{
    /**
     * @param array<string, true> $askable by puzzle id
     * @param array<string, AskedBorrow> $asked by puzzle id
     */
    public function __construct(
        public string $ownerId,
        private array $askable = [],
        private array $asked = [],
    ) {
    }

    public function askedFor(string $puzzleId): null|AskedBorrow
    {
        return $this->asked[$puzzleId] ?? null;
    }

    public function mayAskFor(string $puzzleId): bool
    {
        return isset($this->askable[$puzzleId]) && isset($this->asked[$puzzleId]) === false;
    }
}
