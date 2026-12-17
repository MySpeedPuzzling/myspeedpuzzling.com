<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\OpenCollectionItem;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "This item is still on its list" is said once (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"):
 * both SQL fragments and their PHP twin answer the same for every type, finished or not.
 */
final class OpenCollectionItemTest extends KernelTestCase
{
    use BorrowSeeding;

    public function testOnlyListsThatFinishSomethingKeepADoneSection(): void
    {
        self::assertSame([CollectionType::Wishlist, CollectionType::Ordered, CollectionType::ToDo], CollectionType::which(static fn (CollectionType $type): bool => $type->keepsDone()));
    }

    public function testSqlAndPhpAgreeOnEveryType(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $player = $this->seedPlayer('Collector');
        $expected = [];

        foreach ([null, ...CollectionType::cases()] as $type) {
            $collection = null;

            if ($type !== null) {
                $collection = $this->seedCustomCollection($player, true);
                $database->update('collection', ['type' => $type->value], ['id' => $collection]);
            }

            foreach ([null, TestClock::now()] as $doneAt) {
                $puzzle = $this->seedPuzzle(500, ($type->value ?? 'main') . ($doneAt !== null ? ' done' : ' open'));
                $this->seedOwned($player, $puzzle, $collection);
                $database->update('collection_item', ['done_at' => $doneAt?->format('Y-m-d H:i:s')], ['puzzle_id' => $puzzle]);
                $expected[$puzzle] = OpenCollectionItem::is($doneAt, $type);
            }
        }

        self::assertCount(3, array_filter($expected, static fn (bool $open): bool => $open === false));

        $condition = OpenCollectionItem::condition('ci');
        $joined = OpenCollectionItem::joinedCondition('ci', 'c');
        $rows = $database->fetchAllAssociative(
            "SELECT ci.puzzle_id, {$condition} AS stands_alone, {$joined} AS joined
            FROM collection_item ci
            LEFT JOIN collection c ON c.id = ci.collection_id
            WHERE ci.player_id = :player",
            ['player' => $player],
        );

        self::assertEquals($expected, array_column($rows, 'stands_alone', 'puzzle_id'));
        self::assertEquals($expected, array_column($rows, 'joined', 'puzzle_id'));
    }
}
