<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetYourCopy;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What "Your copy" shows beside its form, in one statement (docs/features/collections/home-collection/README.md
 * "Your copy"): the puzzle, the collection and whether everybody sees it, the player's other collections holding the
 * puzzle, to whom it is lent. Only the owner's own item.
 */
final class GetYourCopyTest extends KernelTestCase
{
    public function testTheOwnersItemInAPublicCollection(): void
    {
        self::bootKernel();

        $copy = self::getContainer()->get(GetYourCopy::class)->ofOwnItem(CollectionItemFixture::ITEM_01, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertNotNull($copy);
        self::assertSame([CollectionItemFixture::ITEM_01, PuzzleFixture::PUZZLE_500_01, 500], [$copy->itemId, $copy->puzzleId, $copy->piecesCount]);
        self::assertSame('My Ravensburger Collection', $copy->collectionName);
        self::assertSame(CollectionVisibility::Public, $copy->collectionVisibility);
        self::assertTrue($copy->isSeenByEverybody());
        self::assertSame([], $copy->alsoIn);
        self::assertFalse($copy->lentOut);
        self::assertNull($copy->lentTo);
    }

    public function testTheOtherCollectionsHoldingThePuzzleAndToWhomItIsLent(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        // The same puzzle in the main collection too, and lent to a player
        $database->executeStatement(
            'INSERT INTO collection_item (id, collection_id, player_id, puzzle_id, comment, added_at) VALUES (:id, NULL, :playerId, :puzzleId, NULL, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'playerId' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );
        $database->executeStatement(
            'INSERT INTO lent_puzzle (id, puzzle_id, owner_player_id, current_holder_player_id, lent_at) VALUES (:id, :puzzleId, :owner, :holder, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'holder' => PlayerFixture::PLAYER_REGULAR],
        );

        $copy = self::getContainer()->get(GetYourCopy::class)->ofOwnItem(CollectionItemFixture::ITEM_01, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertNotNull($copy);
        // The main collection has no name of its own - the template names it
        self::assertSame([null], $copy->alsoIn);
        self::assertTrue($copy->lentOut);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $copy->lentTo);
    }

    public function testAPrivateCollectionIsNotSeenByEverybody(): void
    {
        self::bootKernel();

        $copy = self::getContainer()->get(GetYourCopy::class)->ofOwnItem(CollectionItemFixture::ITEM_04, PlayerFixture::PLAYER_REGULAR);

        self::assertNotNull($copy);
        self::assertSame(CollectionVisibility::Private, $copy->collectionVisibility);
        self::assertFalse($copy->isSeenByEverybody());
    }

    public function testSomebodyElsesItemIsNotThere(): void
    {
        self::bootKernel();

        self::assertNull(self::getContainer()->get(GetYourCopy::class)->ofOwnItem(CollectionItemFixture::ITEM_01, PlayerFixture::PLAYER_REGULAR));
        self::assertNull(self::getContainer()->get(GetYourCopy::class)->ofOwnItem(Uuid::uuid7()->toString(), PlayerFixture::PLAYER_WITH_STRIPE));
    }
}
