<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;

/**
 * What "Copy these puzzles to other nights" puts on a night (docs/features/leagues/puzzle-plan.md "One night's puzzles
 * on others"): the puzzles in the organiser's order with their own labels, and how they are solved. Unboxed is no part of
 * it - every night keeps its own.
 */
readonly final class RoundPuzzleSet
{
    /**
     * @param list<string> $puzzleIds in the organiser's order (RoundPuzzleLabel::sort())
     * @param list<null|string> $labels the organiser's own label of each, null = the letter of its place
     */
    public function __construct(
        public array $puzzleIds,
        public array $labels,
        public RoundPuzzleFormat $format,
        public null|int $toSolve,
    ) {
    }

    public static function ofRound(CompetitionRound $round): self
    {
        $rows = RoundPuzzleLabel::sort(
            array_values($round->roundPuzzles->toArray()),
            static fn (CompetitionRoundPuzzle $row): array => [$row->position, $row->id->toString()],
        );

        return new self(
            array_map(static fn (CompetitionRoundPuzzle $row): string => $row->puzzle->id->toString(), $rows),
            array_map(static fn (CompetitionRoundPuzzle $row): null|string => $row->label, $rows),
            $round->puzzleFormat,
            $round->puzzlesToSolve,
        );
    }

    /**
     * One short text for the whole set: a page sends back what it showed, and a set changed since is noticed
     */
    public function signature(): string
    {
        return hash('xxh128', json_encode([$this->puzzleIds, $this->labels, $this->format->value, $this->toSolve], JSON_THROW_ON_ERROR));
    }

    /**
     * The same boxes, in whatever order and however they are solved
     */
    public function hasSamePuzzlesAs(self $other): bool
    {
        return count($this->puzzleIds) === count($other->puzzleIds) && array_diff($this->puzzleIds, $other->puzzleIds) === [];
    }
}
