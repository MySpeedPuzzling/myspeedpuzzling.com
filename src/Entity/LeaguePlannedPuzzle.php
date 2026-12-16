<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * The puzzle a team of a league is to work on on one night (docs/features/leagues/puzzle-plan.md) - the organiser's plan,
 * never a result: what was really played stays in the round's results. Points at the round itself, not at the week's row
 * (SetLeagueWeeks writes those anew on every save); a row of a round that is no longer the team's night is ignored on
 * read. `by_hand` = the organiser chose it, so "Shuffle" leaves it. Written only under LeagueLock (PlanLeaguePuzzles,
 * SetLeaguePlannedPuzzles), changed in place. Organiser-only, like LeaguePuzzleSetItem.
 */
#[Entity]
#[UniqueConstraint(name: 'league_planned_puzzle_unique', columns: ['entrant_id', 'round_id'])]
class LeaguePlannedPuzzle
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueEntrant $entrant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $byHand = false,
    ) {
    }

    public function choose(Puzzle $puzzle, bool $byHand): void
    {
        $this->puzzle = $puzzle;
        $this->byHand = $byHand;
    }

    /**
     * MergeLeagueEntrants: the night moves with the team merged into another one that has no puzzle for it.
     */
    public function mergedInto(LeagueEntrant $entrant): void
    {
        $this->entrant = $entrant;
    }

    /**
     * Puzzle merge (and its revert): the plan means the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
