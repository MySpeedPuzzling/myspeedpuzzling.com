<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\TransactionRating;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ConversationStatus;
use SpeedPuzzling\Web\Value\TransactionRole;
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
     * Whatever points at the offer that goes lets go of it: the chat stays, without an offer, and so does a sale with its
     * rating. A merge with such a chat failed before.
     *
     * @param list<string> $stays
     */
    #[DataProvider('offersWithAChat')]
    public function testWhatHangsOnTheOfferThatGoes(string $goes, string $kept, array $stays): void
    {
        $this->seedOffers($this->seller, [$goes, $kept]);
        $ids = [];

        foreach ([$goes, $kept] as $offer) {
            $ids[$offer] = $this->offerIdOf($this->puzzlesOf($offer)[0]);
        }

        $buyer = $this->seedPlayer('Buyer');
        $chats = [];

        foreach ($ids as $offer => $id) {
            $chats[$offer] = $this->seedChat($buyer, $id);
            $this->database()->executeStatement(
                "INSERT INTO sell_swap_list_item_event (sell_swap_list_item_id, competition_id, added_at) SELECT :offer, id, '2026-01-01 12:00:00' FROM competition ORDER BY id LIMIT 1",
                ['offer' => $id],
            );
            $this->database()->executeStatement(
                "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, actor_id, participant_ids, listing_id, pieces_count, weight, facts, created_at) VALUES (:id, 'listing', :key, '2026-01-01 12:00:00', :seller, '[]', :offer, 500, 0, '{}', '2026-01-01 12:00:00')",
                ['id' => Uuid::uuid7()->toString(), 'key' => 'listing:' . $id, 'seller' => $this->seller, 'offer' => $id],
            );
        }

        // Asked for by the buyer, and offered by the seller in exchange for something else
        $this->askFor($buyer, [$this->seller => [$ids[$goes]]]);
        $asked = $this->itemIdFor($this->requestIdOf($buyer, $this->seller), $ids[$goes]);
        $other = $this->seedPlayer('Other');
        $swap = $this->seedListing($other, $this->puzzles['B']);
        $this->seedListingType($swap, 'swap');
        $this->seedListingType($ids[$goes], 'swap');
        $this->askFor($this->seller, [$other => [$swap]], [$other => [$ids[$goes]]]);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM listing_request_offer WHERE listing_id = :id', ['id' => $ids[$goes]]));
        $this->database()->executeStatement("UPDATE sell_swap_list_item SET reserved = true, reserved_for_name = 'Somebody' WHERE id = :id", ['id' => $ids[$goes]]);

        $sale = $this->seedBoxSale($this->seller, $this->puzzlesOf('X+A'), $buyer);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TransactionRating(Uuid::uuid7(), $this->found(SoldSwappedItem::class, $sale), $this->found(Player::class, $buyer), $this->found(Player::class, $this->seller), 5, null, TestClock::now(), TransactionRole::Buyer));
        $entityManager->flush();
        $entityManager->clear();

        $mergeRequestId = $this->merge(['X']);

        self::assertSame($stays, $this->offersOf($this->seller));
        self::assertSame([null, 'Y'], $this->chat($chats[$goes]), 'The chat stays, about the puzzle and no offer');
        self::assertSame($ids[$kept], $this->chat($chats[$kept])[0], 'A chat about the other offer keeps it');
        self::assertSame('unavailable', $this->itemStatus($asked));
        self::assertSame([null], $this->database()->fetchFirstColumn('SELECT o.listing_id FROM listing_request_offer o INNER JOIN listing_request r ON r.id = o.request_id WHERE r.buyer_id = :seller', ['seller' => $this->seller]));

        foreach (['sell_swap_list_item_event' => 'sell_swap_list_item_id', 'feed_event' => 'listing_id'] as $table => $column) {
            self::assertSame([$ids[$kept]], $this->database()->fetchFirstColumn("SELECT {$column} FROM {$table} WHERE {$column} IN (:goes, :kept)", ['goes' => $ids[$goes], 'kept' => $ids[$kept]]), $table);
        }

        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM transaction_rating WHERE sold_swapped_item_id = :sale', ['sale' => $sale]));

        $this->revert($mergeRequestId);

        // The offer does not come back, so the chat has none; the puzzle it was about does
        self::assertSame([null, $goes], $this->chat($chats[$goes]));
        self::assertSame($ids[$kept], $this->chat($chats[$kept])[0]);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function offersWithAChat(): iterable
    {
        yield 'both alone' => ['X', 'Y', ['Y']];
        yield 'the merged one alone, the other in a box' => ['X', 'A+Y', ['A+Y']];
        yield 'the merged one in a box, the other alone' => ['Y', 'X+A', ['Y+A']];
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

    private function seedChat(string $buyer, string $offerId): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $offer = $this->found(SellSwapListItem::class, $offerId);
        $chat = new Conversation(Uuid::uuid7(), $this->found(Player::class, $buyer), $offer->player, ConversationStatus::Accepted, TestClock::now(), $offer, $offer->puzzle);
        $entityManager->persist($chat);
        $entityManager->flush();
        $entityManager->clear();

        return $chat->id->toString();
    }

    /**
     * @return array{null|string, string} the offer it points at, the puzzle it is about
     */
    private function chat(string $chatId): array
    {
        /** @var array{sell_swap_list_item_id: null|string, puzzle_id: string} $row */
        $row = $this->database()->fetchAssociative('SELECT sell_swap_list_item_id, puzzle_id FROM conversation WHERE id = :id', ['id' => $chatId]);

        return [$row['sell_swap_list_item_id'], $this->letterOf($row['puzzle_id'])];
    }

    private function offerIdOf(string $puzzleId): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM sell_swap_list_item WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => $this->seller, 'puzzle' => $puzzleId]);
        self::assertIsString($id);

        return $id;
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
