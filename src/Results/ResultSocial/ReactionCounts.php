<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * The reactions of one result as one viewer sees them (GetResultReactions::countsFor()): the counts are aggregates over
 * everybody (unfiltered, like every count on the site); the flags are the viewer's own.
 */
readonly final class ReactionCounts
{
    public function __construct(
        public string $timeId,
        public int $applause,
        public int $want,
        public bool $applauded = false,
        // The result's puzzle is on the viewer's wishlist - the filled ♡ (one meaning site-wide, D-want)
        public bool $wished = false,
        // The result's puzzle is in the viewer's collection - no ♡ toggle (wanting what you own means nothing)
        public bool $owned = false,
    ) {
    }

    public static function none(string $timeId): self
    {
        return new self($timeId, 0, 0);
    }

    /**
     * @return array{applause: int, want: int, applauded: bool, wished: bool, owned: bool}
     */
    public function toArray(): array
    {
        return [
            'applause' => $this->applause,
            'want' => $this->want,
            'applauded' => $this->applauded,
            'wished' => $this->wished,
            'owned' => $this->owned,
        ];
    }
}
