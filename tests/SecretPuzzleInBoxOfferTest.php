<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Query\GetEventOffers;
use SpeedPuzzling\Web\Query\GetEventsWithSellersGoing;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Query\GetPuzzleCard;
use SpeedPuzzling\Web\Query\GetRequestableListings;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetWishlistMarketplaceAvailability;
use SpeedPuzzling\Web\Results\EventWithSellersGoing;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\SellSwapListItemOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\AiExport;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedQuery;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An offer of a whole box one of whose puzzles is kept hidden (`hide_until` ahead) is its seller's alone, whichever of its
 * puzzles that is (SecretPuzzlesOnLists, docs/features/multi-box/README.md "Offering a whole box"). **Add every new reader of
 * offers.** The hidden puzzle is asked for as the first of the offer and as another one: a reader that looks at the first
 * puzzle alone passes one of the two.
 */
final class SecretPuzzleInBoxOfferTest extends WebTestCase
{
    use BoxOfferSeeding;

    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BUYER = PlayerFixture::PLAYER_REGULAR;
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;
    // The seller is going there, PLAYER_ADMIN runs it
    private const string EVENT = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;

    /** Of an offer with a hidden puzzle: their own list and the marketplace as they see it */
    private const array THE_SELLERS_OWN = ['marketplace', 'marketplace, number', 'marketplace, brands', 'marketplace, artists', "seller's list", "seller's list, number", "seller's card", 'puzzle, number', 'puzzle, offers', "puzzle's card", 'event'];

    /** Never tells the seller of their own offer */
    private const array NOT_FOR_THE_SELLER = ['home'];

    public function testNoNumberOfOffersOnAListOfPuzzlesCountsAHiddenOne(): void
    {
        self::createClient();
        $known = $this->seedPuzzle(1000, 'Wombat Meadow');
        $hidden = $this->seedPuzzle(500, 'Numbat Lighthouse', hideUntil: self::farAhead());
        $this->seedListing(self::SELLER, $known);
        $this->seedListing(self::SELLER, $hidden);
        $this->seedBoxOffer(self::SELLER, [$known, $hidden]);
        $this->seedBoxOffer(self::SELLER, [$hidden, $known]);

        self::assertSame([$known => 1], self::getContainer()->get(GetSellSwapListItems::class)->countByPuzzleIds([$known, $hidden]));
    }

    public function testNobodyWritesAboutTheOffer(): void
    {
        $browser = self::createClient();
        $brand = $this->seedManufacturer('Quokka Puzzles');
        $known = $this->seedPuzzle(1000, 'Wombat Meadow', $brand);
        $alsoKnown = $this->seedPuzzle(1000, 'Bilby Station', $brand);
        $hidden = $this->seedPuzzle(500, 'Numbat Lighthouse', $brand, hideUntil: self::farAhead());
        $openBox = $this->seedBoxOffer(self::SELLER, [$known, $alsoKnown]);
        $hiddenFirst = $this->seedBoxOffer(self::SELLER, [$hidden, $known]);
        $hiddenSecond = $this->seedBoxOffer(self::SELLER, [$known, $hidden]);
        TestingLogin::asPlayer($browser, self::BUYER);

        $browser->request('GET', '/en/messages/new/offer/' . $openBox);
        self::assertResponseIsSuccessful();

        foreach (['the first' => $hiddenFirst, 'another' => $hiddenSecond] as $which => $offer) {
            $browser->request('GET', '/en/messages/new/offer/' . $offer);
            self::assertResponseStatusCodeSame(404, "{$which} puzzle of the box is hidden");
        }
    }

    /**
     * What each viewer is told with the offer standing there is what they are told without it - rows and numbers.
     */
    public function testTheOfferIsLikeNotThereForEverybodyButItsSeller(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        $brand = $this->seedManufacturer('Quokka Puzzles');
        $known = $this->seedPuzzle(1000, 'Wombat Meadow', $brand);
        $alsoKnown = $this->seedPuzzle(1000, 'Bilby Station', $brand);
        $hidden = $this->seedPuzzle(500, 'Numbat Lighthouse', $brand, hideUntil: self::farAhead());
        $database->insert('puzzle_artist', ['puzzle_id' => $known, 'artist_id' => ArtistFixture::ARTIST_ONDREJ, 'position' => 0]);
        $this->seedListing(self::SELLER, $known);
        $database->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::MODERATOR]);

        $viewers = ['a guest' => null, 'a buyer' => self::BUYER, 'the organiser, an admin' => PlayerFixture::PLAYER_ADMIN, 'a moderator' => self::MODERATOR, 'the seller' => self::SELLER];
        $without = array_map(fn (null|string $viewer): array => $this->told($viewer, $known), $viewers);

        foreach (['another one is hidden' => [$known, $hidden], 'the first one is hidden' => [$hidden, $known], 'all of them are known' => [$known, $alsoKnown]] as $case => $puzzles) {
            $offer = $this->seedBoxOffer(self::SELLER, $puzzles);
            $database->insert('sell_swap_list_item_event', ['sell_swap_list_item_id' => $offer, 'competition_id' => self::EVENT, 'added_at' => '2026-01-01 12:00:00']);
            $database->executeStatement(
                "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, participant_ids, facts, created_at, listing_id, actor_id)
                VALUES (:id, 'listing', :key, " . TestClock::SQL_NOW . ", '[]', '{}', " . TestClock::SQL_NOW . ', :listing, :seller)',
                ['id' => Uuid::uuid7()->toString(), 'key' => 'listing:' . $offer, 'listing' => $offer, 'seller' => self::SELLER],
            );

            foreach ($viewers as $who => $viewer) {
                $told = $this->told($viewer, $known);
                $differs = array_keys(array_filter($told, static fn (mixed $answer, string $what): bool => $answer !== $without[$who][$what], ARRAY_FILTER_USE_BOTH));

                if ($case === 'all of them are known') {
                    // No canary without this: every one of the answers does tell of an offer there is
                    self::assertSame($viewer === self::SELLER ? array_values(array_diff(array_keys($told), self::NOT_FOR_THE_SELLER)) : array_keys($told), $differs, "{$case}, {$who}");
                } elseif ($viewer === self::SELLER) {
                    self::assertSame(self::THE_SELLERS_OWN, $differs, "{$case}, {$who}");
                } else {
                    self::assertSame([], $differs, "{$case}: {$who} is told of the offer.");
                }
            }

            // Its pages, as a guest gets them
            $this->look(null);

            // The list writes no offer's id for a guest, but the words its search field finds the offer by
            foreach (['/en/marketplace' => $offer, '/en/sell-swap-list/' . self::SELLER => 'happy days'] as $url => $tells) {
                $browser->restart();
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                self::assertSame($case === 'all of them are known', str_contains((string) $browser->getResponse()->getContent(), $tells), "{$case}: {$url}");
            }

            $database->executeStatement('DELETE FROM feed_event WHERE listing_id = :id', ['id' => $offer]);
            $database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);
        }
    }

    /**
     * Only its picture is hidden: the offer stays, but this puzzle counts as one nobody knows of yet - for the seller too.
     */
    public function testNoFilterNumberOrOrderTellsOfAPuzzleWhosePictureIsHidden(): void
    {
        self::createClient();
        $container = self::getContainer();
        $database = $this->database();
        $quokka = $this->seedManufacturer('Quokka Puzzles');
        $numbat = $this->seedManufacturer('Numbat Games');
        $known = $this->seedPuzzle(1000, 'Wombat Meadow', $quokka);
        $picture = $this->seedPuzzle(500, 'Bilby Station', $numbat, hideImageUntil: self::farAhead());
        $between = $this->seedPuzzle(1000, 'Echidna Bay', $quokka);

        foreach ([$picture => 1.0, $between => 2.0, $known => 3.0] as $puzzle => $score) {
            $this->seedDifficulty($puzzle, (int) $score);
            $database->executeStatement('UPDATE puzzle_difficulty SET difficulty_score = :score WHERE puzzle_id = :id', ['score' => $score, 'id' => $puzzle]);
        }

        $single = $this->seedListing(self::SELLER, $between);
        $database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::BUYER, 'puzzle_id' => $picture, 'added_at' => '2026-01-01 12:00:00']);
        $market = $container->get(GetMarketplaceListings::class);
        $offers = $container->get(GetSellSwapListItems::class);

        foreach ([[$known, $picture], [$picture, $known]] as $puzzles) {
            $offer = $this->seedBoxOffer(self::SELLER, $puzzles);
            $database->insert('sell_swap_list_item_photo', ['id' => Uuid::uuid7()->toString(), 'listing_id' => $offer, 'path' => 'players/x/listing-y.jpg', 'position' => 1, 'created_at' => '2026-01-01 12:00:00']);

            foreach ([null, self::BUYER, self::SELLER] as $viewer) {
                $this->look($viewer);
                $quokkas = $market->search(manufacturerId: $quokka, sort: 'easiest', viewerId: $viewer);
                self::assertSame([$single, $offer], array_column($quokkas, 'itemId'), 'Its known puzzle finds the box, and gives it its place.');
                self::assertSame([$offer, $single], array_column($market->search(manufacturerId: $quokka, sort: 'hardest'), 'itemId'));
                self::assertSame([0, false], [$quokkas[1]->photoCount, $quokkas[1]->onViewerWishlist]);
                self::assertSame([], $market->search(manufacturerId: $numbat));
                self::assertSame([], $market->search(searchTerm: 'bilby'));
                self::assertSame([], $market->search(manufacturerId: $quokka, difficultyTiers: [1]));
                self::assertSame([], $market->search(puzzleId: $picture));
                self::assertSame([], $market->search(wishlistPlayerId: self::BUYER, manufacturerId: $quokka));
                self::assertNotContains($numbat, array_column($market->getManufacturersWithActiveListings(), 'manufacturer_id'));
                self::assertSame([0, []], [$offers->countByPuzzleId($picture), $offers->countByPuzzleIds([$picture])]);
                $row = array_find($offers->byPlayerId(self::SELLER), static fn (SellSwapListItemOverview $item): bool => $item->sellSwapListItemId === $offer);
                self::assertNotNull($row);
                self::assertStringNotContainsString('bilby', (string) $row->searchNames);
                self::assertSame([], $row->photoPaths);
            }

            $database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function told(null|string $viewer, string $known): array
    {
        $this->look($viewer);
        $container = self::getContainer();
        $market = $container->get(GetMarketplaceListings::class);
        $offers = $container->get(GetSellSwapListItems::class);
        /** @var list<string> $listings */
        $listings = $this->database()->fetchFirstColumn('SELECT id::text FROM sell_swap_list_item WHERE player_id = :id', ['id' => self::SELLER]);
        $going = array_find($container->get(GetEventsWithSellersGoing::class)->load(), static fn (EventWithSellersGoing $event): bool => $event->event->competitionId === self::EVENT);
        $atEvent = $container->get(GetEventOffers::class)->summary(self::EVENT, null);
        $feed = $container->get(GetHomeFeedRows::class)->page(new FeedQuery($viewer, 'cz', [], FeedChip::Market, new FeedPreferences(), null, null, TestClock::now()->modify('-1 day'), 100));
        $export = [];

        foreach ($container->get(GetAiExportRows::class)->rows(AiExport::Market) as $row) {
            $export[] = $row['id'];
        }

        return [
            'marketplace' => array_column($market->search(limit: 500, viewerId: $viewer), 'itemId'),
            'marketplace, number' => $market->count(),
            'marketplace, brands' => array_column($market->getManufacturersWithActiveListings(), 'listing_count', 'manufacturer_name'),
            'marketplace, artists' => array_column($market->getArtistsWithActiveListings(), 'listing_count', 'artist_name'),
            'seller\'s list' => array_column($offers->byPlayerId(self::SELLER), 'sellSwapListItemId'),
            'seller\'s list, number' => $offers->countByPlayerId(self::SELLER),
            'seller\'s card' => $container->get(GetPlayerCard::class)->byPlayerId(self::SELLER, false)->forSaleCount,
            'puzzle, number' => $offers->countByPuzzleId($known),
            'puzzle, offers' => $offers->offersOfPuzzle($known)?->count,
            'puzzle\'s card' => $container->get(GetPuzzleCard::class)->byId($known)->offersCount,
            'puzzle lists' => $offers->countByPuzzleIds([$known]),
            'wishlist' => $container->get(GetWishlistMarketplaceAvailability::class)->forPuzzles([$known], null, null)[$known]->offers,
            'asking for several' => array_keys($container->get(GetRequestableListings::class)->forListings($viewer ?? self::BUYER, $listings)),
            'event' => [$atEvent->bringingCount, $atEvent->askCount],
            'events with sellers' => [$going?->bringingCount, $going?->askCount],
            'home' => array_column($feed, 'listingId'),
            'export' => $export,
        ];
    }

    private function look(null|string $viewer): void
    {
        $viewer === null ? TestingViewer::signOut(self::getContainer()) : TestingViewer::signIn(self::getContainer(), $viewer);
        self::getContainer()->get(CollectionAccess::class)->reset();
    }

    private static function farAhead(): DateTimeImmutable
    {
        return new DateTimeImmutable('2099-01-01 00:00:00');
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
