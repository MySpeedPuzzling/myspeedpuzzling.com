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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\PuzzleAddedToCollection;
use SpeedPuzzling\Web\Exceptions\InvalidCopies;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

#[Entity]
#[UniqueConstraint(columns: ['collection_id', 'player_id', 'puzzle_id'])]
#[Index(columns: ['done_by_result_id'])]
#[Index(columns: ['earlier_done_by_result_id'])]
class CollectionItem implements EntityWithEvents
{
    use HasEvents;

    public const int MAX_COPIES = 99;

    /**
     * How many of this puzzle the owner keeps in this collection, 1 to MAX_COPIES (docs/features/collections/
     * home-collection/README.md "The model", D4). Public like the comment - a "2 copies" badge is for everybody. How
     * many the player owns is the largest number over their items of the puzzle; a copy to another collection takes
     * the number along, two items becoming one keep the larger one (never the sum: the same box may be listed twice).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $copies = 1;

    /**
     * The owner's own values on this item, keyed by custom field id (docs/features/custom-fields.md "Collection
     * items") - null = none. Private on purpose: collection pages are often public and their lists are shared, so
     * nothing but the three methods below reaches the column, and CustomValuesCoverageTest lists who may call them.
     *
     * @var null|array<string, string|int|float|bool|list<string>>
     */
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private null|array $customValues = null;

    /**
     * When the puzzle was finished on a list that keeps a Done section (docs/features/collections/types-and-look.md
     * "Done (To do, Ordered, Wishlist)"): solved on a To do list, arrived on an Ordered one - or marked done by hand. Null = open.
     * Private to the owner: nobody else is told about a finished item, nor counts it (OpenCollectionItem). Kept when the
     * collection's type changes, and ignored by the types without a Done section.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $doneAt = null;

    /**
     * The result that finished it, null = finished by hand or by arriving. No foreign key: a deleted result is found by
     * this id and opens the item again (Services\ToDoItems).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $doneByResultId = null;

    /**
     * Since when it waits on this list, null = since it was added ($addedAt). Set when the item came here another way -
     * moved or copied (both keep the older $addedAt), added once more, opened again by hand: only a result after that
     * finishes it, never the one the player had before.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $openSince = null;

    /**
     * Who put the puzzle on the owner's list, when it was one of the people it is shared with (docs/features/collections/
     * types-and-look.md "Adding together"). The item is the owner's all the same. Null = the owner - or somebody whose
     * account is gone: $addedBySomeoneElse tells the two apart.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $addedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $addedBySomeoneElse = false;

    /**
     * The owner had finished it when somebody else added it once more: the Done they get back when that person (or a
     * manager) takes the puzzle off again - an item of the owner is never deleted that way.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $earlierDoneAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: UuidType::NAME, nullable: true)]
    public null|UuidInterface $earlierDoneByResultId = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Collection $collection,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Player $player,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT, length: 500, nullable: true)]
        public null|string $comment,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
        $this->recordThat(new PuzzleAddedToCollection(
            $this->id,
            $this->player->id->toString(),
            $this->puzzle->id->toString(),
            $this->countsAsOwned(),
        ));
    }

    /**
     * Does this item say the player has the puzzle at home? The one rule: OwnedCollectionItem. Reads the collection's
     * type - load many items with their collection (CollectionItemRepository::findOwned…()).
     */
    public function countsAsOwned(): bool
    {
        return OwnedCollectionItem::in($this->collection?->type, $this->collection?->organization !== null);
    }

    /**
     * Is it still on its list, for everybody who sees the list? The one rule: OpenCollectionItem.
     */
    public function isOpen(): bool
    {
        return OpenCollectionItem::is($this->doneAt, $this->collection?->type);
    }

    public function waitingSince(): DateTimeImmutable
    {
        return $this->openSince ?? $this->addedAt;
    }

    /**
     * Finished: solved (with the result that did it), arrived or marked done by hand. One that is finished already keeps
     * its date - only the result may change (the first one was deleted, another one counts too).
     */
    public function finish(DateTimeImmutable $now, null|UuidInterface $resultId = null): void
    {
        $this->doneAt ??= $now;
        $this->doneByResultId = $resultId;
    }

    /**
     * A new item of the owner that one of the people they share the list with put there.
     */
    public function markAddedBy(Player $player): void
    {
        $this->addedBy = $player;
        $this->addedBySomeoneElse = true;
    }

    /**
     * Somebody else adds a puzzle the owner has under Done: on the list again as that person's, with the owner's Done
     * kept aside.
     */
    public function openedAgainBy(Player $player, DateTimeImmutable $now): void
    {
        $doneAt = $this->doneAt;
        $doneByResultId = $this->doneByResultId;

        $this->openAgain($now);
        $this->earlierDoneAt = $doneAt;
        $this->earlierDoneByResultId = $doneByResultId;
        $this->markAddedBy($player);
    }

    /**
     * Somebody else takes off again what was the owner's before: back under their Done, as it was.
     */
    public function goBackToDone(): void
    {
        $this->doneAt = $this->earlierDoneAt;
        $this->doneByResultId = $this->earlierDoneByResultId;
        $this->becomeTheOwners();
    }

    /**
     * The owner did something of their own with it (moved it, opened it again), or it became one with an item of theirs:
     * nobody else has a right to it any more.
     */
    public function becomeTheOwners(): void
    {
        $this->addedBy = null;
        $this->addedBySomeoneElse = false;
        $this->earlierDoneAt = null;
        $this->earlierDoneByResultId = null;
    }

    /**
     * Two items of one list become one: whoever added both stays, else it is the owner's.
     */
    public function keepWhoAddedBoth(self $leaving): void
    {
        $sameAdder = $this->addedBy !== null && $leaving->addedBy !== null && $this->addedBy->id->equals($leaving->addedBy->id);
        $bothFormer = $this->addedBySomeoneElse && $leaving->addedBySomeoneElse && $this->addedBy === null && $leaving->addedBy === null;

        if (($sameAdder || $bothFormer) && $this->earlierDoneAt === null && $leaving->earlierDoneAt === null) {
            return;
        }

        $this->becomeTheOwners();
    }

    /**
     * Open again because the player wants the puzzle on the list once more (by hand, or added again): results they had
     * until now finish nothing.
     */
    public function openAgain(DateTimeImmutable $now): void
    {
        // Somebody else had opened what was the owner's - now the owner wants it there themselves
        if ($this->earlierDoneAt !== null) {
            $this->becomeTheOwners();
        }

        $this->resultNoLongerFinishes();
        $this->startsWaiting($now);
    }

    /**
     * Open again because the result that finished it is gone or does not count any more - as if it had never been.
     */
    public function resultNoLongerFinishes(): void
    {
        $this->doneAt = null;
        $this->doneByResultId = null;
    }

    /**
     * The item came onto this list now, whatever its (older) added date says. Nothing waits outside of the lists that
     * keep a Done section.
     */
    public function startsWaiting(DateTimeImmutable $now): void
    {
        $this->openSince = $this->collection?->type->keepsDone() === true ? $now : null;
    }

    /**
     * Undo puts it back on its list: it waits since when it waited before.
     */
    public function goOnWaitingSince(null|DateTimeImmutable $openSince): void
    {
        $this->openSince = $this->collection?->type->keepsDone() === true ? $openSince : null;
    }

    /**
     * Two merged puzzles on one list: finished on either = finished.
     */
    public function takeDoneFrom(self $leaving): void
    {
        if ($this->doneAt === null && $leaving->doneAt !== null) {
            $this->doneAt = $leaving->doneAt;
            $this->doneByResultId = $leaving->doneByResultId;
        }
    }

    public function changeComment(null|string $comment): void
    {
        $this->comment = $comment;
    }

    /**
     * @throws InvalidCopies
     */
    public function changeCopies(int $copies): void
    {
        if ($copies < 1 || $copies > self::MAX_COPIES) {
            throw new InvalidCopies();
        }

        $this->copies = $copies;
    }

    /**
     * Two items of one player become one (CollectionItemRows::becomeOne()): the staying item keeps the larger number of
     * copies - never the sum, the same box may have been listed in both collections.
     */
    public function keepTheLargerCopiesOf(self $leaving): void
    {
        if ($leaving->player->id->equals($this->player->id) === false) {
            throw new LogicException('Copies never move between two players.');
        }

        $this->copies = max($this->copies, $leaving->copies);
    }

    /**
     * The owner's own values - for the owner's edit form, their export and the writers, never for a page anybody else
     * can open.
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
     * Two items of one player become one (the puzzle was already in the target collection, two puzzles were merged):
     * what this item holds stays, only the fields it does not hold are filled from the item that goes away.
     */
    public function fillCustomValueGapsFrom(self $leaving): void
    {
        if ($leaving->player->id->equals($this->player->id) === false) {
            throw new LogicException('Custom values never move between two players.');
        }

        $own = $this->customValues();
        $filled = $leaving->customValues()->with($own->values);

        if ($filled->values !== $own->values) {
            $this->changeCustomValues($filled);
        }
    }

    /**
     * Moving is not re-adding: the item keeps its id, added date, comment and the owner's own values (null = the
     * system collection). The caller makes sure the target does not hold the puzzle yet (unique per collection, player and puzzle).
     *
     * From a list of puzzles the player does not (necessarily) have into a collection of their own ones = they got the
     * puzzle: the same event as adding it, with the same effects.
     *
     * Finished on one list says nothing about another: it is open where it comes to, and waits there from now on.
     */
    public function moveTo(null|Collection $collection, DateTimeImmutable $now): void
    {
        $wasOwned = $this->countsAsOwned();
        $this->collection = $collection;
        $this->openAgain($now);
        $this->becomeTheOwners();

        if ($wasOwned === false && $this->countsAsOwned()) {
            $this->recordThat(new PuzzleAddedToCollection(
                $this->id,
                $this->player->id->toString(),
                $this->puzzle->id->toString(),
                countsAsOwned: true,
            ));
        }
    }
}
