<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItemBoxPuzzle;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * Offers and sales of a whole box (docs/features/multi-box/README.md "Offering a whole box"), written past the handlers.
 * The first puzzle is on the offer, the others are its rows. A puzzle twice in one offer is refused: the database does not
 * see it (two tables), and every number of offers of that puzzle would count the offer twice (OfferedPuzzle::pairs()).
 */
trait BoxOfferSeeding
{
    use BorrowSeeding;

    /**
     * A box of the catalogue with its puzzles in this order, not offered by anybody
     *
     * @param list<string> $puzzleIds
     */
    protected function seedBox(array $puzzleIds, int $puzzlesCount, string $boxName = 'Happy Days'): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $box = new PuzzleBox(Uuid::uuid7(), $boxName, null, $puzzlesCount, TestClock::now(), Uuid::uuid7(), new PuzzleNames());
        $entityManager->persist($box);

        foreach ($puzzleIds as $index => $puzzleId) {
            $entityManager->persist(new PuzzleBoxItem(Uuid::uuid7(), $box, $this->found(Puzzle::class, $puzzleId), $index + 1));
        }

        $entityManager->flush();
        $entityManager->clear();

        return $box->id->toString();
    }

    /**
     * @param non-empty-list<string> $puzzleIds
     */
    protected function seedBoxOffer(string $sellerId, array $puzzleIds, string $boxName = 'Happy Days'): string
    {
        self::assertCount(count($puzzleIds), array_unique($puzzleIds), 'A puzzle is in an offer once.');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $puzzles = array_map(fn (string $id): Puzzle => $this->found(Puzzle::class, $id), $puzzleIds);
        $box = new PuzzleBox(Uuid::uuid7(), $boxName, null, max(2, count($puzzles)), TestClock::now(), Uuid::uuid7(), new PuzzleNames());
        $listing = new SellSwapListItem(
            id: Uuid::uuid7(),
            player: $this->found(Player::class, $sellerId),
            puzzle: $puzzles[0],
            listingType: ListingType::Sell,
            price: 40.0,
            condition: PuzzleCondition::LikeNew,
            comment: null,
            addedAt: TestClock::now(),
            puzzleBox: $box,
        );
        $entityManager->persist($box);
        $entityManager->persist($listing);

        foreach (array_slice($puzzles, 1) as $index => $puzzle) {
            $entityManager->persist(new SellSwapListItemBoxPuzzle(Uuid::uuid7(), $listing, $puzzle, $index + 2));
        }

        $entityManager->flush();
        $entityManager->clear();

        return $listing->id->toString();
    }

    /**
     * @param non-empty-list<string> $puzzleIds
     */
    protected function seedBoxSale(string $sellerId, array $puzzleIds, null|string $buyerId = null, string $boxName = 'Happy Days'): string
    {
        self::assertCount(count($puzzleIds), array_unique($puzzleIds), 'A puzzle is in a sale once.');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $sale = new SoldSwappedItem(
            id: Uuid::uuid7(),
            seller: $this->found(Player::class, $sellerId),
            puzzle: $this->found(Puzzle::class, $puzzleIds[0]),
            buyerPlayer: $buyerId === null ? null : $this->found(Player::class, $buyerId),
            buyerName: null,
            listingType: ListingType::Sell,
            price: 40.0,
            soldAt: TestClock::now(),
            boxName: $boxName,
            boxPuzzlesCount: max(2, count($puzzleIds)),
        );
        $entityManager->persist($sale);

        foreach (array_slice($puzzleIds, 1) as $index => $puzzleId) {
            $entityManager->persist(new SoldSwappedItemBoxPuzzle(Uuid::uuid7(), $sale, $this->found(Puzzle::class, $puzzleId), $index + 2));
        }

        $entityManager->flush();
        $entityManager->clear();

        return $sale->id->toString();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function found(string $class, string $id): object
    {
        $entity = self::getContainer()->get(EntityManagerInterface::class)->find($class, $id);
        self::assertNotNull($entity);

        return $entity;
    }
}
