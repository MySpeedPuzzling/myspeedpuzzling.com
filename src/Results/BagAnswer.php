<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a sent form says to "What did you solve?" (AddFormBags). Neither a bag nor a new one = the whole, as the form says.
 */
readonly final class BagAnswer
{
    public function __construct(
        public PuzzleOverview $whole,
        // As the form shows it again when something else is refused
        public BagQuestion $question,
        public null|PuzzleBag $bag = null,
        public null|NewBag $newBag = null,
    ) {
    }

    public function isBag(): bool
    {
        return $this->bag !== null || $this->newBag !== null;
    }

    /**
     * "One bag", but not which one or not enough about it: nothing is saved, least of all the whole
     */
    public function isRefused(): bool
    {
        return $this->question->problems !== [];
    }
}
