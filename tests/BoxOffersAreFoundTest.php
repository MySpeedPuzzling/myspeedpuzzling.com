<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetPuzzleCard;
use SpeedPuzzling\Web\Query\GetPuzzleIdsForSitemap;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTransactionRatings;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\GetWishlistMarketplaceAvailability;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\MarketplaceListingItem;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedQuery;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleSearchList;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An offer of a whole box is found by every puzzle in it and counted once (OfferedPuzzle,
 * docs/features/multi-box/README.md "Offering a whole box"). In the box: FIRST, a 1000-piece Quokka, and OTHER, a 500-piece
 * Numbat. A third puzzle, a 500-piece Quokka, is not. **Add every new reader that asks for the offers of a puzzle.**
 */
final class BoxOffersAreFoundTest extends KernelTestCase
{
    use BoxOfferSeeding;

    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BUYER = PlayerFixture::PLAYER_REGULAR;

    private string $quokka;
    private string $numbat;
    private string $first;
    private string $other;
    private string $third;
    private string $offer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->quokka = $this->seedManufacturer('Quokka Puzzles');
        $this->numbat = $this->seedManufacturer('Numbat Games');
        $this->first = $this->seedPuzzle(1000, 'Wombat Meadow', $this->quokka);
        $this->other = $this->seedPuzzle(500, 'Bilby Station', $this->numbat);
        $this->third = $this->seedPuzzle(500, 'Echidna Bay', $this->quokka);
        $this->offer = $this->seedBoxOffer(self::SELLER, [$this->first, $this->other], 'Bandicoot Days');
        $this->database()->executeStatement("UPDATE player SET sell_swap_list_settings = '{\"currency\": \"EUR\", \"shipping_countries\": [\"cz\"]}' WHERE id = :id", ['id' => self::SELLER]);
    }

    public function testEveryNumberOfOffersOfAPuzzle(): void
    {
        $container = self::getContainer();
        $offers = $container->get(GetSellSwapListItems::class);
        $market = $container->get(GetMarketplaceListings::class);
        $wished = $container->get(GetWishlistMarketplaceAvailability::class)->forPuzzles([$this->first, $this->other, $this->third], null, 'cz');
        $sitemap = $container->get(GetPuzzleIdsForSitemap::class)->withMarketplaceOffers();

        foreach ([$this->first => 1, $this->other => 1, $this->third => 0] as $puzzle => $expected) {
            self::assertSame($expected, $offers->countByPuzzleId($puzzle));
            self::assertSame($expected, $offers->countByPuzzleIds([$puzzle])[$puzzle] ?? 0);
            self::assertSame($expected, $offers->offersOfPuzzle($puzzle)?->count);
            self::assertSame($expected, $container->get(GetPuzzleCard::class)->byId($puzzle)->offersCount);
            self::assertSame($expected, $market->count(puzzleId: $puzzle));
            self::assertSame($expected === 1 ? [$this->offer] : [], $this->ids($market->search(puzzleId: $puzzle)));
            self::assertSame([$expected, $expected], [($wished[$puzzle] ?? null)->offers ?? 0, ($wished[$puzzle] ?? null)->shipsToViewer ?? 0]);
            self::assertSame($expected === 1, in_array($puzzle, $sitemap, true));
            // The price of a box is not the price of one puzzle: nothing for Google
            self::assertSame([], $offers->marketplaceOffersByPuzzleId($puzzle));
        }

        // The box is one offer, under each of its brands once
        $brands = array_column($market->getManufacturersWithActiveListings(), 'listing_count', 'manufacturer_id');
        self::assertSame([1, 1], [$brands[$this->quokka] ?? 0, $brands[$this->numbat] ?? 0]);
    }

    public function testOnlyAPuzzleOfferedInABoxHasItsName(): void
    {
        $this->seedListing(self::SELLER, $this->third);
        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId(self::SELLER);

        self::assertSame(['Bandicoot Days', 'Bandicoot Days', null], array_map(static fn (string $puzzle): null|string => $statuses->sellSwapBoxes[$puzzle] ?? null, [$this->first, $this->other, $this->third]));
        self::assertArrayHasKey($this->third, $statuses->sellSwapItemIds);
    }

    public function testOneAndTheSamePuzzlePassesTheFilters(): void
    {
        $this->seedDifficulty($this->first, 2);
        $this->seedDifficulty($this->other, 5);
        $market = self::getContainer()->get(GetMarketplaceListings::class);
        $found = [$this->offer];

        self::assertSame($found, $this->ids($market->search(manufacturerId: $this->quokka)));
        self::assertSame($found, $this->ids($market->search(manufacturerId: $this->numbat, piecesMin: 500, piecesMax: 500)));
        self::assertSame($found, $this->ids($market->search(manufacturerId: $this->numbat, difficultyTiers: [5])));
        self::assertSame([], $market->search(manufacturerId: $this->quokka, piecesMin: 500, piecesMax: 500), 'The Quokka in the box has 1000 pieces.');
        self::assertSame([], $market->search(manufacturerId: $this->quokka, difficultyTiers: [5]));
        self::assertSame(0, $market->count(manufacturerId: $this->quokka, piecesMin: 500, piecesMax: 500));

        // Words: of any puzzle in it, in every order; the brand of one and the name of the other name nothing
        foreach (['wombat', 'bilby', 'bilby numbat'] as $words) {
            foreach (['relevance', 'newest'] as $sort) {
                self::assertSame($found, $this->ids($market->search(searchTerm: $words, sort: $sort)), "{$words}, {$sort}");
            }

            self::assertSame(1, $market->count(searchTerm: $words));
        }

        self::assertSame([], $market->search(searchTerm: 'bilby quokka'));

        // The box's own name finds the box
        $boxId = $this->database()->fetchOne('SELECT puzzle_box_id FROM sell_swap_list_item WHERE id = :id', ['id' => $this->offer]);

        foreach ([$this->first, $this->other] as $position => $puzzle) {
            $this->database()->insert('puzzle_box_item', ['id' => Uuid::uuid7()->toString(), 'puzzle_box_id' => $boxId, 'puzzle_id' => $puzzle, 'position' => $position + 1]);
        }

        self::assertSame($found, $this->ids($market->search(searchTerm: 'bandicoot', sort: 'relevance')));
    }

    public function testTheOrderOfTheMarketplace(): void
    {
        $easy = $this->seedPuzzle(500, 'Zebra', $this->numbat);
        $hard = $this->seedPuzzle(500, 'Aardvark', $this->numbat);
        $easyOffer = $this->seedListing(self::SELLER, $easy);
        $hardOffer = $this->seedListing(self::SELLER, $hard);

        // The box holds the easiest and the hardest
        foreach ([$this->first => 1.0, $easy => 2.0, $hard => 5.0, $this->other => 6.0] as $puzzle => $score) {
            $this->seedDifficulty($puzzle, 3);
            $this->database()->executeStatement('UPDATE puzzle_difficulty SET difficulty_score = :score WHERE puzzle_id = :id', ['score' => $score, 'id' => $puzzle]);
        }

        $market = self::getContainer()->get(GetMarketplaceListings::class);
        $order = fn (string $sort): array => array_values(array_intersect(
            $this->ids($market->search(sort: $sort, limit: 500)),
            [$this->offer, $easyOffer, $hardOffer],
        ));

        self::assertSame([$this->offer, $easyOffer, $hardOffer], $order('easiest'));
        self::assertSame([$this->offer, $hardOffer, $easyOffer], $order('hardest'));
        // By the box's name, not by its first puzzle's
        self::assertSame([$hardOffer, $this->offer, $easyOffer], $order('name_asc'));
        self::assertSame([$easyOffer, $this->offer, $hardOffer], $order('name_desc'));
    }

    public function testAWishForAnyOfItsPuzzles(): void
    {
        $this->database()->executeStatement(
            "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, participant_ids, facts, created_at, listing_id, actor_id)
            VALUES (:id, 'listing', 'listing:box', " . TestClock::SQL_NOW . ", '[]', '{}', " . TestClock::SQL_NOW . ', :listing, :seller)',
            ['id' => Uuid::uuid7()->toString(), 'listing' => $this->offer, 'seller' => self::SELLER],
        );
        $market = self::getContainer()->get(GetMarketplaceListings::class);
        $isWished = function () use ($market): array {
            $offers = $market->search(manufacturerId: $this->numbat, viewerId: self::BUYER);
            self::assertSame([$this->offer], $this->ids($offers));
            $rows = self::getContainer()->get(GetHomeFeedRows::class)->page(new FeedQuery(self::BUYER, 'cz', [], FeedChip::All, new FeedPreferences(), null, null, TestClock::now()->modify('-1 day'), 100));

            return [
                $offers[0]->onViewerWishlist,
                $market->search(wishlistPlayerId: self::BUYER, manufacturerId: $this->numbat) !== [],
                array_any($rows, fn (FeedRow $row): bool => $row->listingId === $this->offer),
            ];
        };

        self::assertSame([false, false, false], $isWished());
        $this->database()->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::BUYER, 'puzzle_id' => $this->other, 'added_at' => '2026-01-01 12:00:00']);
        self::assertSame([true, true, true], $isWished());
    }

    public function testTheSellersOwnPuzzles(): void
    {
        $container = self::getContainer();
        $offers = $container->get(GetSellSwapListItems::class);

        foreach ([$this->first => true, $this->other => true, $this->third => false] as $puzzle => $isOffered) {
            self::assertSame($isOffered ? $this->offer : null, $offers->listingIdOf(self::SELLER, $puzzle));
            self::assertSame($isOffered, $offers->isPuzzleInSellSwapList(self::SELLER, $puzzle));
        }

        self::assertFalse($offers->hasSellOrSwapAmong(self::SELLER, [$this->other]));
        $this->database()->executeStatement("UPDATE sell_swap_list_item SET listing_type = 'both' WHERE id = :id", ['id' => $this->offer]);
        self::assertTrue($offers->hasSellOrSwapAmong(self::SELLER, [$this->other]));
        self::assertFalse($offers->hasSellOrSwapAmong(self::SELLER, [$this->third]));

        $statuses = $container->get(GetUserPuzzleStatuses::class)->byPlayerId(self::SELLER);
        self::assertSame([$this->offer, $this->offer, null], array_map(static fn (string $puzzle): null|string => $statuses->sellSwapItemIds[$puzzle] ?? null, [$this->first, $this->other, $this->third]));

        // Offered alone too: that offer is the puzzle's
        $alone = $this->seedListing(self::SELLER, $this->other, reserved: true);
        $container->get(GetUserPuzzleStatuses::class)->reset();
        $statuses = $container->get(GetUserPuzzleStatuses::class)->byPlayerId(self::SELLER);
        self::assertSame([$this->offer, $alone], [$statuses->sellSwapItemIds[$this->first], $statuses->sellSwapItemIds[$this->other]]);
        self::assertSame($alone, $offers->listingIdOf(self::SELLER, $this->other));

        // The list itself holds the box once, found by every name in it
        $rows = array_values(array_filter($offers->byPlayerId(self::SELLER), fn ($row): bool => $row->sellSwapListItemId === $this->offer));
        self::assertCount(1, $rows);
        self::assertSame($rows[0]->searchNames, $offers->byItemId($this->offer)->searchNames);

        foreach (['wombat meadow', 'bilby station', 'bandicoot days'] as $name) {
            self::assertStringContainsString("\n{$name}\n", (string) $rows[0]->searchNames);
        }

        // The puzzle database, "only from my sell/swap list"
        $search = $container->get(SearchPuzzle::class);
        $inMyList = static fn (string $brand): int => $search->countByUserInput($brand, null, PiecesRange::any(), null, list: PuzzleSearchList::tryFrom('sell-swap'), listPlayerId: self::SELLER);
        self::assertSame([1, 1], [$inMyList($this->quokka), $inMyList($this->numbat)]);
    }

    public function testPuzzlesOfACollectionTheHolderOffers(): void
    {
        $collection = $this->seedCustomCollection(self::SELLER, public: true);

        foreach ([$this->first, $this->other, $this->third] as $puzzle) {
            $this->seedOwned(self::SELLER, $puzzle, $collection);
        }

        self::assertSame(2, self::getContainer()->get(GetOrganizationCollectionLoans::class)->listingsAmong($collection, self::SELLER));
    }

    public function testForSaleHereInAnEventsList(): void
    {
        $event = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;
        $list = EventCollectionSeeding::ofEvent($this->database(), $event);
        $this->database()->insert('sell_swap_list_item_event', ['sell_swap_list_item_id' => $this->offer, 'competition_id' => $event, 'added_at' => '2026-01-01 12:00:00']);

        foreach ([$this->first, $this->other, $this->third] as $puzzle) {
            EventCollectionSeeding::entry($this->database(), $list, self::SELLER, $puzzle);
        }

        $view = self::getContainer()->get(EventCollectionAccess::class)->get($list, self::BUYER);
        $forSale = [];

        foreach (self::getContainer()->get(GetEventCollectionPuzzles::class)->newest($view, 50)->puzzles as $puzzle) {
            $forSale[$puzzle->puzzleId] = $puzzle->bringers[0]->listingType !== null;
        }

        self::assertSame([true, true, false], array_map(static fn (string $puzzle): bool => $forSale[$puzzle], [$this->first, $this->other, $this->third]));
    }

    public function testTheRatingOfASaleInAChatAboutAnyOfItsPuzzles(): void
    {
        $sale = $this->seedBoxSale(self::SELLER, [$this->first, $this->other], self::BUYER);
        $ratings = self::getContainer()->get(GetTransactionRatings::class);

        foreach ([$this->first => $sale, $this->other => $sale, $this->third => null] as $puzzle => $expected) {
            self::assertSame($expected, $ratings->forConversation($puzzle, self::SELLER, self::BUYER, self::BUYER)?->soldSwappedItemId);
            $chat = Uuid::uuid7()->toString();
            $this->database()->executeStatement(
                "INSERT INTO conversation (id, initiator_id, recipient_id, puzzle_id, status, created_at) VALUES (:id, :buyer, :seller, :puzzle, 'accepted', " . TestClock::SQL_NOW . ')',
                ['id' => $chat, 'buyer' => self::BUYER, 'seller' => self::SELLER, 'puzzle' => $puzzle],
            );
            self::assertSame($expected, ($ratings->forConversationList(self::BUYER)[$chat] ?? null)?->soldSwappedItemId);
        }
    }

    /**
     * @param array<MarketplaceListingItem> $offers
     * @return list<string>
     */
    private function ids(array $offers): array
    {
        return array_values(array_map(static fn (MarketplaceListingItem $item): string => $item->itemId, $offers));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
