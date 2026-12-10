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
        // No registered owner opted out of applause (docs/features/home-feed/phase-4-comments.md): false = the count
        // shows as text without the toggle - what was given stays, nothing new (D-optout-reach)
        public bool $ownersAccept = true,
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
