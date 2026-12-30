<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a puzzle merge and its revert do with offers and sales of a whole box (MergedPuzzlesInOffers). X is merged into Y;
 * "X" is an offer of the puzzle alone, "X+A" one of a box that begins with X.
 */
final class BoxOffersInPuzzleMergeTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    /** @var array<string, string> letter => puzzle id */
    private array $puzzles = [];
    private string $seller;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seller = $this->seedPlayer('Seller');

        foreach (['X', 'Z', 'Y', 'A', 'B'] as $letter) {
            $this->puzzles[$letter] = $this->seedPuzzle(500, 'Puzzle ' . $letter);
        }
    }

    /**
     * @param list<string> $before
     * @param list<string> $merged
     * @param list<string> $reverted
     */
    #[DataProvider('offers')]
    public function testOffersMoveAndComeBack(array $before, array $merged, array $reverted): void
    {
        $this->seedOffers($this->seller, $before);
        // Somebody who offers only the puzzle that stays has nothing to do with it
        $other = $this->seedPlayer('Other');
        $this->seedOffers($other, ['Y', 'A+B']);
        $places = $this->places('sell_swap_list_item_box_puzzle');

        $mergeRequestId = $this->merge(['X']);

        self::assertSame($merged, $this->offersOf($this->seller));
        self::assertSame(['A+B', 'Y'], $this->offersOf($other));

        $this->revert($mergeRequestId);

        self::assertSame($reverted, $this->offersOf($this->seller));
        self::assertSame(['A+B', 'Y'], $this->offersOf($other));
        self::assertSame($places, $this->places('sell_swap_list_item_box_puzzle'), 'Every place of a box is back: id, puzzle and position');
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function offers(): iterable
    {
        yield 'alone' => [['X'], ['Y'], ['X']];
        yield 'both alone: the one of the puzzle that stays' => [['X', 'Y'], ['Y'], ['Y']];
        yield 'first in a box' => [['X+A'], ['Y+A'], ['X+A']];
        yield 'later in a box' => [['A+X'], ['A+Y'], ['A+X']];
        yield 'first in a box, the other alone: the box stays' => [['X+A', 'Y'], ['Y+A'], ['X+A']];
        yield 'later in a box, the other alone: the box stays' => [['A+X', 'Y'], ['A+Y'], ['A+X']];
        yield 'alone, the other first in a box' => [['X', 'Y+A'], ['Y+A'], ['Y+A']];
        yield 'alone, the other later in a box' => [['X', 'A+Y'], ['A+Y'], ['A+Y']];
        yield 'both in one box, the merged one first' => [['X+A+Y'], ['Y+A'], ['X+A+Y']];
        yield 'both in one box, the other first' => [['Y+A+X'], ['Y+A'], ['Y+A+X']];
        yield 'both in one box, none first' => [['A+X+B+Y'], ['A+B+Y'], ['A+X+B+Y']];
        yield 'nothing else in the box' => [['X+Y'], ['Y'], ['X+Y']];
        yield 'two boxes that begin with them' => [['X+A', 'Y+B'], ['Y+A', 'Y+B'], ['X+A', 'Y+B']];
        yield 'one first, one later' => [['X+A', 'B+Y'], ['B+Y', 'Y+A'], ['B+Y', 'X+A']];
    }

    /**
     * @param list<string> $before
     * @param list<string> $merged
     */
    #[DataProvider('sales')]
    public function testSalesMoveAndComeBack(array $before, array $merged): void
    {
        foreach ($before as $sale) {
            $this->seedBoxSale($this->seller, $this->puzzlesOf($sale));
        }

        $places = $this->places('sold_swapped_item_box_puzzle');
        $mergeRequestId = $this->merge(['X']);

        self::assertSame($merged, $this->salesOf($this->seller));

        $this->revert($mergeRequestId);

        self::assertSame($before, $this->salesOf($this->seller));
        self::assertSame($places, $this->places('sold_swapped_item_box_puzzle'));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function sales(): iterable
    {
        yield 'first' => [['X+A'], ['Y+A']];
        yield 'later' => [['A+X'], ['A+Y']];
        yield 'both in one box' => [['A+X+Y', 'X+B+Y', 'Y+X+A'], ['A+Y', 'Y+A', 'Y+B']];
        yield 'the same box sold twice' => [['X+A', 'X+A'], ['Y+A', 'Y+A']];
    }

    /**
     * The second duplicate's place has to know what the first one did - the database does not before the flush
     */
    public function testTwoDuplicatesAtOnce(): void
    {
        $this->seedOffers($this->seller, ['X+A+Z', 'B+Z+X']);
        $second = $this->seedPlayer('Second');
        $this->seedOffers($second, ['X', 'A+Z']);
        $this->seedBoxSale($this->seller, $this->puzzlesOf('A+Z+X'));

        $this->merge(['X', 'Z']);

        self::assertSame(['B+Y', 'Y+A'], $this->offersOf($this->seller));
        self::assertSame(['A+Y'], $this->offersOf($second));
        self::assertSame(['A+Y'], $this->salesOf($this->seller));
    }

    public function testAsksForTheSingleOfferThatGoesAreClosed(): void
    {
        $this->seedOffers($this->seller, ['X+A']);
        $single = $this->seedListing($this->seller, $this->puzzles['Y']);
        $buyer = $this->seedPlayer('Buyer');
        $this->askFor($buyer, [$this->seller => [$single]]);
        $item = $this->itemIdFor($this->requestIdOf($buyer, $this->seller), $single);
        self::assertSame('waiting', $this->itemStatus($item));

        $this->merge(['X']);

        self::assertSame(['Y+A'], $this->offersOf($this->seller));
        self::assertSame('unavailable', $this->itemStatus($item));
    }

    /**
     * A sold or removed offer has nowhere to give the place back to
     */
    public function testRevertAfterTheOfferIsGone(): void
    {
        $offer = $this->seedBoxOffer($this->seller, $this->puzzlesOf('X+A+Y'));
        $mergeRequestId = $this->merge(['X']);
        $this->database()->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);

        $this->revert($mergeRequestId);

        self::assertSame([], $this->offersOf($this->seller));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle WHERE id = :id', ['id' => $this->puzzles['X']]));
    }

    /**
     * @param list<string> $offers
     */
    private function seedOffers(string $seller, array $offers): void
    {
        foreach ($offers as $offer) {
            $puzzles = $this->puzzlesOf($offer);

            if (count($puzzles) === 1) {
                $this->seedListing($seller, $puzzles[0]);
            } else {
                $this->seedBoxOffer($seller, $puzzles);
            }
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private function puzzlesOf(string $letters): array
    {
        return array_map(fn (string $letter): string => $this->puzzles[$letter], explode('+', $letters));
    }

    /**
     * @return list<string>
     */
    private function offersOf(string $seller): array
    {
        return $this->contents('sell_swap_list_item', 'listing_id', 'player_id', $seller);
    }

    /**
     * @return list<string>
     */
    private function salesOf(string $seller): array
    {
        return $this->contents('sold_swapped_item', 'sale_id', 'seller_id', $seller);
    }

    /**
     * @return list<string> what is in each offer or sale, in the order of its box
     */
    private function contents(string $table, string $key, string $owner, string $player): array
    {
        /** @var list<array{first: string, others: null|string}> $rows */
        $rows = $this->database()->fetchAllAssociative(
            "SELECT o.puzzle_id AS first, (SELECT string_agg(b.puzzle_id::text, ',' ORDER BY b.position) FROM {$table}_box_puzzle b WHERE b.{$key} = o.id) AS others
             FROM {$table} o WHERE o.{$owner} = :player",
            ['player' => $player],
        );
        $contents = array_map(
            fn (array $row): string => implode('+', array_map($this->letterOf(...), [$row['first'], ...($row['others'] === null ? [] : explode(',', $row['others']))])),
            $rows,
        );
        sort($contents);

        return $contents;
    }

    private function letterOf(string $puzzleId): string
    {
        return (string) array_search($puzzleId, $this->puzzles, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function places(string $table): array
    {
        return $this->database()->fetchAllAssociative("SELECT * FROM {$table} ORDER BY id");
    }

    /**
     * @param non-empty-list<string> $letters
     */
    private function merge(array $letters): string
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $mergeRequestId = Uuid::uuid7()->toString();
        $bus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: $this->puzzles['Y'],
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: array_map(fn (string $letter): string => $this->puzzles[$letter], $letters),
        ));
        $bus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $this->puzzles['Y'],
            mergedName: 'Puzzle Y',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        ));

        foreach ($letters as $letter) {
            self::assertFalse($this->database()->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $this->puzzles[$letter]]), 'The merged puzzle is gone');
        }

        return $mergeRequestId;
    }

    private function revert(string $mergeRequestId): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $this->puzzles['Y'],
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
