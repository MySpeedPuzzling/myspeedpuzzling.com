<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionAlreadyDecided;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;

/**
 * One card of the moderators' "Boxes" queue: these puzzles may come in one box (docs/features/multi-box/README.md).
 * One card per box, however many people or nightly runs point to it - PuzzleBoxSuggestions joins what overlaps.
 *
 * The puzzles are plain ids, like a merge request's: one merged into another meanwhile is that puzzle
 * (GetCurrentPuzzleIds), one deleted is left out, and nothing has to be moved by a merge or its revert.
 */
#[Entity]
#[Index(columns: ['status'])]
class PuzzleBoxSuggestion
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, enumType: PuzzleBoxSuggestionStatus::class)]
    public PuzzleBoxSuggestionStatus $status = PuzzleBoxSuggestionStatus::Pending;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    // No foreign key - the answer outlives the moderator's account, the decision log has their name
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $decidedById = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $suggestedAt,
        /**
         * @var list<string> Lower case
         */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSONB)]
        public array $puzzleIds,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     */
    public function addPuzzles(array $puzzleIds): void
    {
        $this->puzzleIds = array_values(array_unique([...$this->puzzleIds, ...array_map(strtolower(...), $puzzleIds)]));
    }

    public function isPending(): bool
    {
        return $this->status === PuzzleBoxSuggestionStatus::Pending;
    }

    /**
     * @throws PuzzleBoxSuggestionAlreadyDecided
     */
    public function decide(PuzzleBoxSuggestionStatus $answer, DateTimeImmutable $now, UuidInterface $moderatorId): void
    {
        if ($this->isPending() === false) {
            throw new PuzzleBoxSuggestionAlreadyDecided();
        }

        $this->status = $answer;
        $this->decidedAt = $now;
        $this->decidedById = $moderatorId;
    }

    public function close(DateTimeImmutable $now): void
    {
        $this->status = PuzzleBoxSuggestionStatus::Outdated;
        $this->decidedAt = $now;
    }
}
