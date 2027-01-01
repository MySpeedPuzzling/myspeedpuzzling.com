<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\WishedPuzzle;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "The player wishes for this puzzle" is said once (docs/features/collections/types-and-look.md "The Wishlist type"): the
 * SQL fragment and its PHP twin answer the same for every type, finished or not, next to the built-in wishlist or alone.
 */
final class WishedPuzzleTest extends KernelTestCase
{
    use BorrowSeeding;

    public function testOnlyAWishlistCountsAsWished(): void
    {
        self::assertSame([CollectionType::Wishlist], CollectionType::which(static fn (CollectionType $type): bool => $type->countsAsWished()));
    }

    public function testSqlAndPhpAgreeOnEveryType(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $player = $this->seedPlayer('Wisher');
        $other = $this->seedPlayer('Somebody else');
        $expected = [];

        foreach ([null, ...CollectionType::cases()] as $type) {
            $collection = null;

            if ($type !== null) {
                $collection = $this->seedCustomCollection($player, true);
                $database->update('collection', ['type' => $type->value], ['id' => $collection]);
            }

            foreach ([null, TestClock::now()] as $doneAt) {
                foreach ([false, true] as $onTheWishlist) {
                    $puzzle = $this->seedPuzzle(500, ($type->value ?? 'main') . ($doneAt !== null ? ' done' : ' open'));
                    $this->seedOwned($player, $puzzle, $collection);
                    $database->update('collection_item', ['done_at' => $doneAt?->format('Y-m-d H:i:s')], ['puzzle_id' => $puzzle]);

                    if ($onTheWishlist) {
                        $this->seedWished($player, $puzzle);
                    }

                    $expected[$puzzle] = $onTheWishlist || ($type?->countsAsWished() === true && $doneAt === null);
                }
            }
        }

        // Nobody else's wish is the player's
        $others = $this->seedPuzzle(500, 'Of somebody else');
        $this->seedWished($other, $others);
        $othersList = $this->seedCustomCollection($other, true);
        $database->update('collection', ['type' => 'wishlist'], ['id' => $othersList]);
        $this->seedOwned($other, $others, $othersList);
        $expected[$others] = false;

        $wished = WishedPuzzle::condition(':player', 'p.id');
        $asValues = $database->fetchAllKeyValue(
            "SELECT p.id, {$wished} FROM puzzle p WHERE p.id = ANY(:puzzles)",
            ['player' => $player, 'puzzles' => '{' . implode(',', array_keys($expected)) . '}'],
        );

        // Every one on the built-in wishlist, and the open one of the Wishlist collection
        self::assertCount(17, array_filter($expected));
        self::assertEquals($expected, $asValues);

        // The table to join says the same
        $wish = WishedPuzzle::pairs();
        $asTable = $database->fetchFirstColumn("SELECT DISTINCT wish.puzzle_id FROM {$wish} wish WHERE wish.player_id = ? AND wish.wished_at IS NOT NULL", [$player]);
        self::assertEqualsCanonicalizing(array_keys(array_filter($expected)), $asTable);

        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId($player);

        foreach ($expected as $puzzle => $isWished) {
            self::assertSame($isWished, $statuses->isWished($puzzle), $puzzle);
        }

        // Where there is no puzzle the answer is "no", never unknown
        self::assertFalse($database->fetchOne('SELECT ' . WishedPuzzle::condition(':player', 'NULL::uuid'), ['player' => $player]));
    }
}
