<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "This item is a puzzle the player owns" is said once (docs/features/collections/types-and-look.md "Owned - one rule"):
 * both SQL fragments and their PHP twin answer the same for the main collection and for every type there is.
 */
final class OwnedCollectionItemTest extends KernelTestCase
{
    use BorrowSeeding;

    public function testOnlyMyPuzzlesCountAsOwned(): void
    {
        $owned = array_filter(CollectionType::cases(), static fn (CollectionType $type): bool => $type->countsAsOwned());

        self::assertSame([CollectionType::Owned], array_values($owned));
    }

    public function testSqlAndPhpAgreeOnEveryType(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $player = $this->seedPlayer('Collector');
        $expected = [];

        foreach ([null, ...CollectionType::cases()] as $type) {
            $puzzle = $this->seedPuzzle(500, $type->value ?? 'main');
            $collection = null;

            if ($type !== null) {
                $collection = $this->seedCustomCollection($player, true);
                $database->update('collection', ['type' => $type->value], ['id' => $collection]);
            }

            $this->seedOwned($player, $puzzle, $collection);
            $expected[$puzzle] = OwnedCollectionItem::in($type, false);
        }

        // A collection of an organization: never the holder's own puzzles, whatever its type (organization-collections.md O2)
        $organizationId = $database->fetchOne('SELECT id FROM organization LIMIT 1');
        self::assertIsString($organizationId);

        foreach (CollectionType::cases() as $type) {
            $puzzle = $this->seedPuzzle(500, 'org-' . $type->value);
            $collection = $this->seedCustomCollection($player, true);
            $database->update('collection', ['type' => $type->value, 'organization_id' => $organizationId], ['id' => $collection]);
            $this->seedOwned($player, $puzzle, $collection);
            $expected[$puzzle] = OwnedCollectionItem::in($type, true);
            self::assertFalse($expected[$puzzle]);
        }

        self::assertContains(true, $expected);
        self::assertContains(false, $expected);

        $condition = OwnedCollectionItem::condition('ci');
        $joined = OwnedCollectionItem::joinedCondition('c');
        $asValues = $database->fetchAllAssociative(
            "SELECT ci.puzzle_id, {$condition} AS stands_alone, {$joined} AS joined
            FROM collection_item ci
            LEFT JOIN collection c ON c.id = ci.collection_id
            WHERE ci.player_id = :player",
            ['player' => $player],
        );

        self::assertEquals($expected, array_column($asValues, 'stands_alone', 'puzzle_id'));
        self::assertEquals($expected, array_column($asValues, 'joined', 'puzzle_id'));

        // The main collection, and one of a type that counts - the type a collection has when nobody gave it one
        self::assertSame(count(array_filter($expected)), $database->fetchOne("SELECT COUNT(*) FROM collection_item ci WHERE ci.player_id = :player AND {$condition}", ['player' => $player]));
        self::assertSame('owned', $database->fetchOne('SELECT type FROM collection WHERE id = :id', ['id' => $this->seedCustomCollection($player, true)]));
    }
}
