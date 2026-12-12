<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * The applause of one result as one viewer sees it (GetResultReactions::countsFor()): the count is an aggregate over
 * everybody (unfiltered, like every count on the site); the flag is the viewer's own.
 */
readonly final class ReactionCounts
{
    public function __construct(
        public string $timeId,
        public int $applause,
        public bool $applauded = false,
        // The puzzle is secret (no applause - PuzzleSecrecy) / its picture is held back (no story card)
        public bool $secret = false,
        public bool $imageHeld = false,
        // May be applauded at all (GetReactableResult::sqlReactable()) - a list that cannot ask the gate per row (the
        // profile's Recent activity) shows the applause control only then
        public bool $reactable = false,
        // "Applauded by Anna and 3 others" - only when asked for (the result detail, the react answer and the counts
        // refresh of a page that shows the line)
        public null|ApplaudedBy $applaudedBy = null,
    ) {
    }

    public static function none(string $timeId): self
    {
        return new self($timeId, 0);
    }

    /**
     * @return array{applause: int, applauded: bool}
     */
    public function toArray(): array
    {
        return [
            'applause' => $this->applause,
            'applauded' => $this->applauded,
        ];
    }
}
