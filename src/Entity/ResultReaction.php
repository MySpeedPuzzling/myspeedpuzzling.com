<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ReactionKind;

/**
 * One reaction of one player on one result - the result is the post (docs/features/home-feed/phase-3-reactions-share.md
 * "Data"). One row per (result, player, kind); turning a reaction off deletes it. `puzzle` is set for a `want` only: the
 * puzzle that was wanted - counts compare it with the result's current puzzle, so a result moved to another puzzle
 * leaves the old puzzle's wants behind; a puzzle merge rewrites it. Cascades with the result, the reactor (account
 * deletion) and the puzzle. Nothing else reads the counts (D-no-reuse).
 */
#[Entity]
#[UniqueConstraint(name: 'result_reaction_unique', columns: ['solving_time_id', 'player_id', 'kind'])]
#[Index(name: 'result_reaction_player_created', columns: ['player_id', 'created_at'])]
class ResultReaction
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(name: 'solving_time_id', nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleSolvingTime $solvingTime,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Column(length: 10)]
        #[Immutable]
        public ReactionKind $kind,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public DateTimeImmutable $createdAt,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Puzzle $puzzle = null,
    ) {
    }

    /**
     * A `want` left behind when the result was moved to another puzzle counts for nobody (counts compare it with the
     * result's current puzzle), yet it holds the (result, player, kind) slot: wanting the result's puzzle now re-points
     * it at that puzzle as a new want - a delete + insert would hit the unique constraint (Doctrine inserts first).
     */
    public function wantedAgain(Puzzle $puzzle, DateTimeImmutable $at): void
    {
        $this->puzzle = $puzzle;
        $this->createdAt = $at;
    }

    public function wantsPuzzle(string $puzzleId): bool
    {
        return $this->puzzle !== null && $this->puzzle->id->toString() === strtolower($puzzleId);
    }
}
