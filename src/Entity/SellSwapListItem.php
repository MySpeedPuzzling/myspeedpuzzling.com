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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\PuzzleListedForSale;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;

/**
 * One offer of a player's sell/swap list: of one puzzle, or of a whole box with several puzzles (box name set) - then
 * `puzzle` is the box's first one and the others are SellSwapListItemBoxPuzzle rows (docs/features/multi-box/README.md
 * "Offering a whole box").
 *
 * A player offers a puzzle alone once: custom_sell_swap_list_item_one_single, partial (box_name IS NULL). Doctrine writes
 * updates before deletes, so a puzzle merge that lets a single offer go and gives its puzzle to a box's offer would fail
 * on a key over all rows. The plain index serves the lookups by player and puzzle.
 */
#[Entity]
#[Index(columns: ['player_id', 'puzzle_id'])]
class SellSwapListItem implements EntityWithEvents
{
    use HasEvents;

    // The name of the box when it was offered - set = an offer of the whole box. A copy: the box may be renamed, undone or
    // split later, the offer stays what the seller listed
    #[Immutable]
    #[Column(length: PuzzleBox::NAME_MAX_LENGTH, nullable: true)]
    public null|string $boxName;

    // How many puzzles the box has, may be more than the offer names (the catalogue does not know all of them)
    #[Immutable]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $boxPuzzlesCount;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Player $player,
        // Changes only when the puzzle is merged into another one (puzzleMergedInto())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: ListingType::class)]
        public ListingType $listingType,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::FLOAT, nullable: true)]
        public null|float $price,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: PuzzleCondition::class)]
        public PuzzleCondition $condition,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT, nullable: true, length: 500)]
        public null|string $comment,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::BOOLEAN, options: ['default' => true])]
        public bool $publishedOnMarketplace = true,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::BOOLEAN, options: ['default' => false])]
        public bool $reserved = false,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $reservedAt = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: UuidType::NAME, nullable: true)]
        public null|UuidInterface $reservedForPlayerId = null,
        // Somebody without an account, as the seller wrote them - shown to the seller alone, never beside a player
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $reservedForName = null,
        // NULL for an offer of one puzzle, and once the box is undone (boxName still says it was a box)
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|PuzzleBox $puzzleBox = null,
    ) {
        $this->boxName = $puzzleBox?->name;
        $this->boxPuzzlesCount = $puzzleBox?->puzzlesCount;

        // Home's feed: a wishlist match or a Market card (docs/features/home-feed/phase-2-feed.md)
        if ($this->publishedOnMarketplace) {
            $this->recordThat(new PuzzleListedForSale($this->id));
        }
    }

    public function isOfWholeBox(): bool
    {
        return $this->boxName !== null;
    }

    /**
     * Puzzle merge (and its revert): the offer is of the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }

    public function changeListingType(ListingType $listingType): void
    {
        $this->listingType = $listingType;
    }

    public function changePrice(null|float $price): void
    {
        $this->price = $price;
    }

    public function changeCondition(PuzzleCondition $condition): void
    {
        $this->condition = $condition;
    }

    public function changeComment(null|string $comment): void
    {
        $this->comment = $comment;
    }

    public function changePublishedOnMarketplace(bool $publishedOnMarketplace): void
    {
        if ($publishedOnMarketplace && $this->publishedOnMarketplace === false) {
            $this->recordThat(new PuzzleListedForSale($this->id));
        }

        $this->publishedOnMarketplace = $publishedOnMarketplace;
    }

    public function markAsReserved(DateTimeImmutable $now, null|UuidInterface $reservedForPlayerId = null, null|string $reservedForName = null): void
    {
        $this->reserved = true;
        $this->reservedAt = $now;
        $this->reservedForPlayerId = $reservedForPlayerId;
        $this->reservedForName = $reservedForPlayerId === null ? $reservedForName : null;
    }

    public function removeReservation(): void
    {
        $this->reserved = false;
        $this->reservedAt = null;
        $this->reservedForPlayerId = null;
        $this->reservedForName = null;
    }
}
