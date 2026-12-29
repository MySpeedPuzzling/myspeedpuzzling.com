<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\IsPuzzleInUse;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the tables of a whole box's offer promise by themselves (docs/features/multi-box/README.md "Offering a whole box").
 */
final class BoxOfferTablesTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private Connection $database;
    private MessageBusInterface $messageBus;
    private string $seller;
    /** @var non-empty-list<string> */
    private array $puzzles;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->seller = $this->seedPlayer('Seller');
        $this->puzzles = [$this->seedPuzzle(500, 'First'), $this->seedPuzzle(500, 'Second'), $this->seedPuzzle(1000, 'Third')];
    }

    /**
     * The key is partial (custom_sell_swap_list_item_one_single): a box that begins with the puzzle is no second offer of it
     */
    public function testAPuzzleIsOfferedAloneOnlyOnce(): void
    {
        $this->seedBoxOffer($this->seller, $this->puzzles);
        $this->seedListing($this->seller, $this->puzzles[0]);

        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $this->seller]));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->seedListing($this->seller, $this->puzzles[0]);
    }

    public function testEveryPuzzleOfAnOfferedOrSoldBoxIsInUse(): void
    {
        $isPuzzleInUse = self::getContainer()->get(IsPuzzleInUse::class);
        [$first, $offered, $sold] = $this->puzzles;
        self::assertFalse($isPuzzleInUse->check($offered));
        self::assertFalse($isPuzzleInUse->check($sold));

        $this->seedBoxOffer($this->seller, [$first, $offered]);
        self::assertTrue($isPuzzleInUse->check($offered));

        $this->seedBoxSale($this->seller, [$first, $sold]);
        self::assertTrue($isPuzzleInUse->check($sold));
    }

    public function testADeletedAccountTakesItsOffersAlongAndLeavesTheSales(): void
    {
        $offer = $this->seedBoxOffer($this->seller, $this->puzzles);
        $sale = $this->seedBoxSale($this->seller, $this->puzzles, $this->seedPlayer('Buyer'));
        self::assertSame(2, $this->placesOf('sell_swap_list_item_box_puzzle', 'listing_id', $offer));

        $this->messageBus->dispatch(new DeletePlayer($this->seller));

        self::assertFalse($this->database->fetchOne('SELECT 1 FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]));
        self::assertSame(0, $this->placesOf('sell_swap_list_item_box_puzzle', 'listing_id', $offer));
        self::assertSame(
            ['seller_id' => null, 'box_name' => 'Happy Days', 'box_puzzles_count' => 3],
            $this->database->fetchAssociative('SELECT seller_id, box_name, box_puzzles_count FROM sold_swapped_item WHERE id = :id', ['id' => $sale]),
        );
        self::assertSame(2, $this->placesOf('sold_swapped_item_box_puzzle', 'sale_id', $sale));
    }

    public function testAnUndoneBoxLeavesTheOfferAsItWas(): void
    {
        $offer = $this->seedBoxOffer($this->seller, $this->puzzles);
        $boxId = $this->database->fetchOne('SELECT puzzle_box_id FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);
        self::assertIsString($boxId);

        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));

        self::assertSame(
            ['puzzle_box_id' => null, 'box_name' => 'Happy Days', 'box_puzzles_count' => 3],
            $this->database->fetchAssociative('SELECT puzzle_box_id, box_name, box_puzzles_count FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]),
        );
        self::assertSame(2, $this->placesOf('sell_swap_list_item_box_puzzle', 'listing_id', $offer));
    }

    /**
     * A request, what is offered in exchange and a chat outlive the offer: they keep the box's name and number
     */
    public function testARequestAndAChatKeepTheNameOfTheBox(): void
    {
        $offer = $this->seedBoxOffer($this->seller, $this->puzzles);
        $this->seedListingType($offer, 'swap');
        $single = $this->seedListing($this->seller, $this->puzzles[1]);
        $buyer = $this->seedPlayer('Buyer');
        $exchange = $this->seedBoxOffer($buyer, [$this->puzzles[2], $this->puzzles[0]], 'Winter Tales');
        $this->seedListingType($exchange, 'swap');

        $this->askFor($buyer, [$this->seller => [$offer, $single]], [$this->seller => [$exchange]]);
        $this->messageBus->dispatch(new StartConversation($buyer, $this->seller, 'Is the box complete?', $offer));
        $this->messageBus->dispatch(new StartConversation($this->seedPlayer('Another buyer'), $this->seller, 'And this one?', $single));
        $this->database->executeStatement('DELETE FROM sell_swap_list_item');

        $kept = fn (string $table): array => $this->database->fetchAllAssociative("SELECT t.box_name, t.box_puzzles_count FROM {$table} t WHERE t.puzzle_id IN (:first, :second, :third) ORDER BY t.box_name", ['first' => $this->puzzles[0], 'second' => $this->puzzles[1], 'third' => $this->puzzles[2]]);
        $box = ['box_name' => 'Happy Days', 'box_puzzles_count' => 3];
        $onePuzzle = ['box_name' => null, 'box_puzzles_count' => null];

        self::assertSame([$box, $onePuzzle], $kept('listing_request_item'));
        self::assertSame([['box_name' => 'Winter Tales', 'box_puzzles_count' => 2]], $kept('listing_request_offer'));
        self::assertSame([$box, $onePuzzle], $kept('conversation'));
    }

    private function placesOf(string $table, string $column, string $id): int
    {
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$column} = :id", ['id' => $id]);
        self::assertIsInt($count);

        return $count;
    }
}
