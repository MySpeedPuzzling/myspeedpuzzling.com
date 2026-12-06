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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\InvalidCopies;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * A puzzle that left the player's home - sold or swapped - with what its collection items held: the comment, the
 * owner's own values, the photos (CopyPhoto rows re-pointed here), how many copies left and the names of the
 * collections it was in (docs/features/collections/home-collection/README.md "Selling and swapping", D5).
 *
 * The player's own: shown to them alone (My data's "Previously owned", their export). The sale's price and buyer stay on
 * the sold/swapped history row it links to.
 */
#[Entity]
#[Index(columns: ['player_id', 'left_at'])]
class PreviouslyOwnedPuzzle
{
    /**
     * The owner's own values the item(s) held, keyed by custom field id - null = none. Private exactly like
     * CollectionItem's (docs/features/custom-fields.md "Collection items"): nothing but customValues() /
     * changeCustomValues() reaches the column, and CustomValuesCoverageTest lists who may call them.
     *
     * @var null|array<string, string|int|float|bool|list<string>>
     */
    #[Column(type: Types::JSONB, nullable: true)]
    private null|array $customValues = null;

    /**
     * @param list<string> $collectionNames the names of the collections it was in when it left (a snapshot - a
     *        collection renamed or deleted later does not change it); the main collection is the caller's own wording
     *
     * @throws InvalidCopies
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        // The sold/swapped history row of the sale - null once that row is gone (set null by the database)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|SoldSwappedItem $soldSwappedItem,
        // How many copies left with this entry (1 to CollectionItem::MAX_COPIES)
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $copies,
        #[Immutable]
        #[Column(type: Types::TEXT, length: 500, nullable: true)]
        public null|string $comment,
        #[Immutable]
        #[Column(type: Types::JSONB)]
        public array $collectionNames,
        // When the player had it since - the oldest added date of its items, null when not known
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $ownedSince,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $leftAt,
        #[Immutable]
        #[Column(type: Types::STRING, length: 20, enumType: HowPuzzleLeft::class)]
        public HowPuzzleLeft $how,
    ) {
        if ($copies < 1 || $copies > CollectionItem::MAX_COPIES) {
            throw new InvalidCopies();
        }

        if ($soldSwappedItem !== null && $soldSwappedItem->seller?->id->equals($player->id) !== true) {
            throw new LogicException('A previously owned puzzle links only to its own player\'s sale.');
        }

        $this->collectionNames = array_values(array_filter($collectionNames, is_string(...)));
    }

    /**
     * The owner's own values - for the owner's own pages and export, never for a page anybody else can open.
     */
    public function customValues(): CustomValues
    {
        return CustomValues::fromStored($this->customValues);
    }

    public function changeCustomValues(CustomValues $values): void
    {
        $this->customValues = $values->isEmpty() ? null : $values->values;
    }

    /**
     * The puzzle was merged into the survivor of a puzzle merge (ApprovePuzzleMergeRequestHandler) - or comes back from
     * it when the merge is reverted (RevertPuzzleMergeRequestHandler). No unique key to clash on: history rows.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
