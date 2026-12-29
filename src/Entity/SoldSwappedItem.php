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
use SpeedPuzzling\Web\Events\TransactionCompleted;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\SellSwapListSettings;

#[Entity]
class SoldSwappedItem implements EntityWithEvents
{
    use HasEvents;

    #[Column(type: Types::STRING, length: 200, nullable: true)]
    public null|string $sellerName = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $seller,
        // Changes only when the puzzle is merged into another one (puzzleMergedInto())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $buyerPlayer,
        #[Column(nullable: true)]
        public null|string $buyerName,
        #[Immutable]
        #[Column(type: Types::STRING, enumType: ListingType::class)]
        public ListingType $listingType,
        #[Immutable]
        #[Column(type: Types::FLOAT, nullable: true)]
        public null|float $price,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $soldAt,
        // Copied from the listing when it became this sale (AI-92, docs/features/marketplace/13-sold-and-listing-photos.md
        // "What the sale keeps of the listing"): when it was listed (the listing's addedAt) and its condition - the listing itself is deleted. null
        // on sales recorded before 2026-12-12. `price` above already is the listing's price at that moment (there is
        // no separate final price)
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $listedAt = null,
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, enumType: PuzzleCondition::class)]
        public null|PuzzleCondition $condition = null,
        // The currency of the seller's list when it was sold (SellSwapListSettings::shownCurrency(): "EUR", or what they
        // typed). Sales from before 2026-12-26 got the one their seller used that day (Jan's pick); null = none was set, or no price
        #[Immutable]
        #[Column(type: Types::STRING, length: SellSwapListSettings::CURRENCY_LENGTH, nullable: true)]
        public null|string $currency = null,
        // A whole box in one sale: its name and number of puzzles as the listing had them, `puzzle` is its first one and
        // the others are SoldSwappedItemBoxPuzzle rows. NULL = a sale of one puzzle
        #[Immutable]
        #[Column(length: PuzzleBox::NAME_MAX_LENGTH, nullable: true)]
        public null|string $boxName = null,
        #[Immutable]
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $boxPuzzlesCount = null,
    ) {
        // Asks both to rate the other: only with a buyer who has an account
        if ($this->seller !== null && $this->buyerPlayer !== null) {
            $this->recordThat(new TransactionCompleted(
                soldSwappedItemId: $this->id,
                sellerId: $this->seller->id,
                buyerPlayerId: $this->buyerPlayer->id,
            ));
        }
    }

    /**
     * Puzzle merge (and its revert): the sale is of the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }

    public function anonymizeSeller(string $name): void
    {
        $this->sellerName = $name;
        $this->seller = null;
    }

    public function anonymizeBuyer(string $name): void
    {
        $this->buyerName = $name;
        $this->buyerPlayer = null;
    }
}
