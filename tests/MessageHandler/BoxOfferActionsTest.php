<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionItemHoldsMore;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\PublishListingPhotos;
use SpeedPuzzling\Web\Message\RemoveCollectionItemAtOnce;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSellSwapList;
use SpeedPuzzling\Web\Message\RemovePuzzleListingReservations;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromSellSwapList;
use SpeedPuzzling\Web\Message\ReservePuzzleListings;
use SpeedPuzzling\Web\Results\PreviouslyOwned\SaleAtHome;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What a seller does with an offer of a whole box: every puzzle of it leads to the one offer
 * (docs/features/multi-box/README.md "Who writes offers").
 */
final class BoxOfferActionsTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private Connection $database;
    private string $seller;
    private string $first;
    private string $second;
    private string $third;
    private string $alone;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->seller = $this->seedPlayer('Seller');
        $this->first = $this->seedPuzzle(500, 'First');
        $this->second = $this->seedPuzzle(500, 'Second');
        $this->third = $this->seedPuzzle(1000, 'Third');
        $this->alone = $this->seedPuzzle(1000, 'Alone');
    }

    /**
     * One sale and one price; at home every puzzle leaves by itself: the last copy, one of two, or nothing there
     */
    public function testASoldBoxIsOneSaleAndEachPuzzleLeavesHome(): void
    {
        $offer = $this->seedBoxOffer($this->seller, [$this->first, $this->second, $this->third]);
        $buyer = $this->seedPlayer('Buyer', code: 'BXBUYR');
        $this->seedOwned($this->seller, $this->first);
        $this->seedOwned($this->seller, $this->second);
        $this->database->executeStatement('UPDATE collection_item SET copies = 2 WHERE player_id = :seller AND puzzle_id = :second', ['seller' => $this->seller, 'second' => $this->second]);

        $atHome = $this->send(new MarkPuzzleAsSoldOrSwapped($offer, $this->seller, '#BXBUYR'));

        self::assertInstanceOf(SaleAtHome::class, $atHome);
        self::assertSame(SaleAtHome::REMOVED_AND_COPY, $atHome->outcome, 'One answer for all of the box');
        self::assertSame(0, $this->rowsOf('sell_swap_list_item'));
        $sales = $this->database->fetchAllAssociative('SELECT id, puzzle_id, buyer_player_id, price, box_name, box_puzzles_count FROM sold_swapped_item WHERE seller_id = :seller', ['seller' => $this->seller]);
        self::assertCount(1, $sales);
        self::assertSame([$this->first, $buyer, 40.0, 'Happy Days', 3], [$sales[0]['puzzle_id'], $sales[0]['buyer_player_id'], $sales[0]['price'], $sales[0]['box_name'], $sales[0]['box_puzzles_count']]);
        self::assertSame(
            [$this->second => 2, $this->third => 3],
            $this->database->fetchAllKeyValue('SELECT puzzle_id, position FROM sold_swapped_item_box_puzzle WHERE sale_id = :sale ORDER BY position', ['sale' => $sales[0]['id']]),
        );
        self::assertEqualsCanonicalizing(
            [[$this->first, $sales[0]['id']], [$this->second, $sales[0]['id']]],
            $this->database->fetchAllNumeric('SELECT puzzle_id, sold_swapped_item_id FROM previously_owned_puzzle WHERE player_id = :seller', ['seller' => $this->seller]),
        );
        self::assertSame([[$this->second, 1]], $this->database->fetchAllNumeric('SELECT puzzle_id, copies FROM collection_item WHERE player_id = :seller', ['seller' => $this->seller]));
    }

    /**
     * "Also remove its puzzles" switched off speaks for all of the box: no copy leaves, of a puzzle owned twice neither
     */
    public function testWithTheSwitchOffNothingOfTheBoxLeavesHome(): void
    {
        $offer = $this->seedBoxOffer($this->seller, [$this->first, $this->second, $this->third]);
        $this->seedOwned($this->seller, $this->first);
        $this->seedOwned($this->seller, $this->second);
        $this->database->executeStatement('UPDATE collection_item SET copies = 2 WHERE player_id = :seller AND puzzle_id = :second', ['seller' => $this->seller, 'second' => $this->second]);

        $atHome = $this->send(new MarkPuzzleAsSoldOrSwapped($offer, $this->seller, null, keepInCollection: true));

        self::assertInstanceOf(SaleAtHome::class, $atHome);
        self::assertSame(SaleAtHome::KEPT, $atHome->outcome);
        self::assertSame(1, $this->rowsOf('sold_swapped_item', 'seller_id'));
        self::assertSame(0, $this->rowsOf('previously_owned_puzzle'));
        self::assertEquals(
            [$this->first => 1, $this->second => 2],
            $this->database->fetchAllKeyValue('SELECT puzzle_id, copies FROM collection_item WHERE player_id = :seller', ['seller' => $this->seller]),
        );
    }

    /**
     * Two ticked puzzles of one box are one offer; the one that is not on the list is the only one left out
     */
    public function testTickedPuzzlesOfOneBoxAreOneOffer(): void
    {
        $ticked = [$this->second, $this->alone, $this->first, $this->third];
        $offer = $this->seedBoxOffer($this->seller, [$this->first, $this->second]);
        $single = $this->seedListing($this->seller, $this->alone);

        self::assertEquals(new SelectedPuzzlesOutcome(changed: 2, skipped: 1), $this->send(new ReservePuzzleListings($this->seller, $ticked)));
        self::assertEqualsCanonicalizing([$offer, $single], $this->database->fetchFirstColumn('SELECT id FROM sell_swap_list_item WHERE reserved = true AND player_id = :seller', ['seller' => $this->seller]));
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 0, alreadyThere: 2, skipped: 1), $this->send(new ReservePuzzleListings($this->seller, $ticked)));
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 2, skipped: 1), $this->send(new RemovePuzzleListingReservations($this->seller, $ticked)));
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 2, skipped: 1), $this->send(new MarkPuzzlesAsSoldOrSwapped($this->seller, $ticked)));
        self::assertSame(2, $this->rowsOf('sold_swapped_item', 'seller_id'));
        self::assertSame(0, $this->rowsOf('sell_swap_list_item'));

        $this->seedBoxOffer($this->seller, [$this->first, $this->second]);
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 1, skipped: 2), $this->send(new RemovePuzzlesFromSellSwapList($this->seller, $ticked)));
        self::assertSame(0, $this->rowsOf('sell_swap_list_item'));
    }

    /**
     * After a merge a puzzle can be in two of a seller's boxes: the lists show the older one, so that one goes
     */
    public function testRemoveAtAPuzzleTakesTheOfferTheListsShow(): void
    {
        $older = $this->seedBoxOffer($this->seller, [$this->first, $this->second]);
        $newer = $this->seedBoxOffer($this->seller, [$this->third, $this->second], 'Winter Tales');
        $this->database->executeStatement("UPDATE sell_swap_list_item SET added_at = added_at - INTERVAL '1 day' WHERE id = :id", ['id' => $older]);

        $this->send(new RemovePuzzleFromSellSwapList($this->seller, $this->second));

        self::assertSame([$newer], $this->database->fetchFirstColumn('SELECT id FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $this->seller]));
    }

    /**
     * Both boxes hold the only copy: it leaves home once, with one of the two sales
     */
    public function testOneCopyInTwoSoldBoxesLeavesOnce(): void
    {
        $this->seedBoxOffer($this->seller, [$this->first, $this->second]);
        $this->seedBoxOffer($this->seller, [$this->third, $this->second], 'Winter Tales');
        $this->seedOwned($this->seller, $this->second);

        $this->send(new MarkPuzzlesAsSoldOrSwapped($this->seller, [$this->first, $this->third]));

        self::assertSame(2, $this->rowsOf('sold_swapped_item', 'seller_id'));
        self::assertSame(1, $this->rowsOf('previously_owned_puzzle'));
        self::assertSame(0, $this->rowsOf('collection_item'));
    }

    public function testAPuzzleForSaleInABoxDoesNotLeaveTheCollectionAtOnce(): void
    {
        $this->seedOwned($this->seller, $this->second);
        $item = $this->database->fetchOne('SELECT id FROM collection_item WHERE player_id = :seller', ['seller' => $this->seller]);
        self::assertIsString($item);
        $offer = $this->seedBoxOffer($this->seller, [$this->first, $this->second]);
        $remove = new RemoveCollectionItemAtOnce($this->seller, $this->second, $item);

        self::assertInstanceOf(CollectionItemHoldsMore::class, $this->refusalOf($remove));

        $this->database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);
        $this->send($remove);
        self::assertSame(0, $this->rowsOf('collection_item'));
    }

    /**
     * The photos of every puzzle's copy, but none of a puzzle whose picture is hidden - and one shown before that stays
     */
    public function testTheOfferShowsPhotosOfAllItsPuzzles(): void
    {
        $offer = $this->seedBoxOffer($this->seller, [$this->first, $this->second, $this->third]);
        $photos = [];

        foreach (['first' => $this->first, 'second' => $this->second, 'third' => $this->third, 'alone' => $this->alone] as $which => $puzzle) {
            $photos[$which] = $this->seedCopyPhoto($puzzle);
        }

        $this->send(new PublishListingPhotos($this->seller, $offer, [$photos['first'], $photos['second']]));
        self::assertSame([$photos['first'], $photos['second']], $this->shownPhotos($offer));
        self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusalOf(new PublishListingPhotos($this->seller, $offer, [$photos['alone']])));

        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :soon WHERE id IN (:second, :third)', ['soon' => (new DateTimeImmutable('2099-01-01'))->format('Y-m-d H:i:s'), 'second' => $this->second, 'third' => $this->third]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(CopyPhotoNotFound::class, $this->refusalOf(new PublishListingPhotos($this->seller, $offer, [$photos['third']])));

        // The form offers the first one alone now, and the seller unticks it
        $this->send(new PublishListingPhotos($this->seller, $offer, []));
        self::assertSame([$photos['second']], $this->shownPhotos($offer));
    }

    private function seedCopyPhoto(string $puzzle): string
    {
        $this->seedOwned($this->seller, $puzzle);
        $id = Uuid::uuid7()->toString();
        $path = 'private/copies/' . $id . '.jpg';
        self::getContainer()->get(Filesystem::class)->write($path, 'photo');
        $this->database->executeStatement(
            "INSERT INTO copy_photo (id, path, thumbnail_path, position, created_at, player_id, collection_item_id)
             SELECT :id, :path, :path, 0, '2026-01-01', player_id, id FROM collection_item WHERE player_id = :seller AND puzzle_id = :puzzle",
            ['id' => $id, 'path' => $path, 'seller' => $this->seller, 'puzzle' => $puzzle],
        );

        return $id;
    }

    /**
     * @return list<mixed>
     */
    private function shownPhotos(string $offer): array
    {
        return $this->database->fetchFirstColumn('SELECT copy_photo_id FROM sell_swap_list_item_photo WHERE listing_id = :offer ORDER BY position', ['offer' => $offer]);
    }

    private function rowsOf(string $table, string $owner = 'player_id'): int
    {
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$owner} = :seller", ['seller' => $this->seller]);
        self::assertIsInt($count);

        return $count;
    }

    private function send(object $message): mixed
    {
        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch($message)->last(HandledStamp::class)?->getResult();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $result;
    }

    private function refusalOf(object $message): null|\Throwable
    {
        try {
            $this->send($message);
        } catch (\Throwable $refusal) {
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            for ($cause = $refusal; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof CopyPhotoNotFound || $cause instanceof CollectionItemHoldsMore) {
                    return $cause;
                }
            }

            return $refusal;
        }

        return null;
    }
}
