<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\PuzzleChess\PuzzleChessRecord;

/**
 * A game of puzzle chess that was kept (docs/features/puzzle-chess.md "The saved game"). Nobody but its people reads it, and nothing
 * else counts it (PuzzleChessReadersCoverageTest)
 */
#[Entity]
class PuzzleChessGame
{
    /**
     * PuzzleChessRecord::toArray(): the taps and the limits. Never who played
     *
     * @var array<string, mixed>
     */
    #[Column(type: Types::JSON, options: ['jsonb' => true])]
    #[Immutable]
    public array $record;

    /**
     * The side, null for a tie. This and the two times are worked out of the record once, for lists
     */
    #[Column(type: Types::SMALLINT, nullable: true)]
    #[Immutable]
    public null|int $winner;

    #[Column(name: 'used_ms_0')]
    #[Immutable]
    public int $usedMs0;

    #[Column(name: 'used_ms_1')]
    #[Immutable]
    public int $usedMs1;

    /**
     * The result made by "Add the puzzle to our solved ones", once for everybody. Deleted, it can be added again
     */
    #[ManyToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|PuzzleSolvingTime $solvedTime = null;

    public function __construct(
        // Made by the page at "Play"
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Player $savedBy,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Puzzle $puzzle,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $startedAt,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $endedAt,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $savedAt,
        PuzzleChessRecord $record,
    ) {
        $this->record = $record->toArray();
        $this->winner = $record->standing->winner();
        [$this->usedMs0, $this->usedMs1] = $record->standing->used;
    }

    public function isSavedBy(Player $player): bool
    {
        return $this->savedBy !== null && $this->savedBy->id->equals($player->id);
    }

    /**
     * The same game sent again, its answer was lost. Names and the puzzle are not compared: they may have changed here since
     */
    public function hasRecord(PuzzleChessRecord $record): bool
    {
        // The database gives the keys back in an order of its own
        return $this->record == $record->toArray();
    }

    /**
     * Said after the game: the page asks for no puzzle before "Play"
     */
    public function playedWith(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }

    public function addedToSolved(PuzzleSolvingTime $solvedTime): void
    {
        $this->solvedTime = $solvedTime;
    }

    /**
     * The puzzle was merged into another one, or the merge was taken back
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }

    /**
     * Their account is deleted, the others keep the game
     */
    public function forgetWhoSavedIt(): void
    {
        $this->savedBy = null;
    }
}
