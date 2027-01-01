<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Component\DomCrawler\Crawler;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Player;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Query\GetCollectionsSharedWithViewer;
use SpeedPuzzling\Web\Query\GetLentPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerCollectionsWithCounts;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetUnsolvedPuzzles;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Query\GetEventOffers;
use SpeedPuzzling\Web\Query\GetEventsWithSellersGoing;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Query\GetPuzzleCard;
use SpeedPuzzling\Web\Query\GetPuzzleIdsForSitemap;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A puzzle that is still hidden, standing on a player's lists (SecretPuzzlesOnLists, PuzzleSecrecy::sqlCodes()): with the whole
 * puzzle hidden (`hide_until`) its row is its owner's alone - left out for everybody else, rows, numbers and API v1 alike -,
 * and with the puzzle or only its picture hidden (`hide_image_until`) no list tells its EAN or brand code to anybody. **Add
 * every new surface that shows a player's list.**
 *
 * Cast: OWNER = PLAYER_WITH_STRIPE (member, every list public); VISITOR = PLAYER_ADMIN (signed in). Three puzzles stand on
 * every one of the owner's lists: OPEN is the control (its name and codes are there for everybody), PICTURE has its picture
 * hidden, WHOLE is hidden altogether. One page per list and viewer answers for all three.
 */
final class SecretPuzzleListsCanaryTest extends WebTestCase
{
    use ToldOfferSeeding;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string VISITOR = PlayerFixture::PLAYER_ADMIN;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private const string OPEN = PuzzleFixture::PUZZLE_9000;
    private const string PICTURE = PuzzleFixture::PUZZLE_6000;
    private const string WHOLE = PuzzleFixture::PUZZLE_5000;

    /** Puzzle => its name, EAN and brand code: words no page holds for another reason */
    private const array WORDS = [
        self::OPEN => ['Wombat Meadow', '4099999000014', 'QQOPEN71'],
        self::PICTURE => ['Quokka Harbour', '4099999000021', 'QQPICT72'],
        self::WHOLE => ['Numbat Lighthouse', '4099999000038', 'QQWHOL73'],
    ];

    /** Page => do its rows carry the codes for the search (the lend/borrow list has none) */
    private const array PAGES = [
        '/en/puzzle-collection/' . self::OWNER => true,
        '/en/collection/' . self::COLLECTION => true,
        '/en/wish-list/' . self::OWNER => true,
        '/en/sell-swap-list/' . self::OWNER => true,
        '/en/unsolved-puzzles/' . self::OWNER => true,
        '/en/lend-borrow-list/' . self::OWNER => false,
    ];
    private const string SOLVED_PAGE = '/en/solved-puzzles/' . self::OWNER;

    public function testNobodyButTheOwnerSeesAHiddenPuzzleAndNobodyItsCodes(): void
    {
        $browser = self::createClient();
        $this->seedLists();

        foreach (['a guest' => null, 'another player' => self::VISITOR, 'the owner' => self::OWNER] as $who => $viewer) {
            $this->signIn($browser, $viewer);

            foreach (self::PAGES as $url => $withCodes) {
                $this->assertRows($this->page($browser, $url), $viewer === self::OWNER, $withCodes, "{$url} for {$who}");

                if (str_contains($url, 'collection/')) {
                    $this->assertRows(CollectionListAnswers::everything($browser, $url, array_keys(self::WORDS)), $viewer === self::OWNER, true, "what {$url} fetches for {$who}");
                }
            }

            // What the page of a big list fetches, and the list on paper
            $this->assertRows(CollectionListAnswers::everything($browser, '/en/unsolved-puzzles/' . self::OWNER, array_keys(self::WORDS)), $viewer === self::OWNER, true, "what the unsolved puzzles fetch for {$who}");
            $this->assertRows(CollectionListAnswers::everything($browser, '/en/wish-list/' . self::OWNER, array_keys(self::WORDS)), $viewer === self::OWNER, true, "what the wishlist fetches for {$who}");

            if ($viewer === self::OWNER) {
                foreach (['/en/unsolved-puzzles-print', '/en/wish-list-print'] as $print) {
                    $this->assertRows($this->page($browser, $print), true, false, $print);
                }
            }
        }

        // The shelf labels are the owner's own - the codes of a hidden puzzle do not get onto paper either
        $labels = $this->page($browser, '/en/collection/' . self::COLLECTION . '/labels');
        $this->assertRows($labels, true, false, 'shelf labels');
    }

    public function testTheSolvedListKeepsTheSameRule(): void
    {
        $browser = self::createClient();
        $this->seedPuzzles();
        $this->seedSolves();

        foreach (['a guest' => null, 'another player' => self::VISITOR, 'the owner' => self::OWNER] as $who => $viewer) {
            $this->signIn($browser, $viewer);
            $this->assertRows($this->page($browser, self::SOLVED_PAGE), $viewer === self::OWNER, true, "solved puzzles for {$who}");
            // What the page of a big list fetches, and the list on paper
            $this->assertRows(CollectionListAnswers::everything($browser, self::SOLVED_PAGE, array_keys(self::WORDS)), $viewer === self::OWNER, true, "what the solved puzzles fetch for {$who}");
        }

        $this->assertRows($this->page($browser, '/en/solved-puzzles-print'), true, false, 'solved puzzles on paper');
    }

    public function testApiKeepsTheSameRuleInItemsAndNumbers(): void
    {
        $browser = self::createClient();
        $this->seedLists();
        $counts = [];

        foreach ([self::VISITOR, self::OWNER] as $viewer) {
            $this->authenticate($browser, $viewer);
            $isOwner = $viewer === self::OWNER;

            foreach (['collections/default/items', 'collections/' . self::COLLECTION . '/items', 'wishlist', 'unsolved-puzzles', 'lend-borrow', 'sell-swap'] as $path) {
                $this->assertRows($this->page($browser, '/api/v1/players/' . self::OWNER . '/' . $path), $isOwner, false, "API {$path}");
            }

            $library = $this->page($browser, '/api/v1/players/' . self::OWNER . '/library');
            preg_match_all('/"(\w*count)":(\d+)/', $library, $matches);
            $counts[$viewer] = array_map(intval(...), $matches[2]);
        }

        self::assertGreaterThan(5, count($counts[self::OWNER]), 'No canary: the library tells no numbers.');
        self::assertSameSize($counts[self::OWNER], $counts[self::VISITOR]);
        $differences = array_values(array_unique(array_map(
            static fn (int $forOwner, int $forVisitor): int => $forOwner - $forVisitor,
            $counts[self::OWNER],
            $counts[self::VISITOR],
        )));
        self::assertContains(1, $differences, 'No canary: the numbers do not count the hidden puzzle for its owner.');
        self::assertNotContains(-1, $differences);
    }

    public function testEveryNumberIsTheNumberOfTheRows(): void
    {
        self::createClient();
        $this->seedLists();
        $container = self::getContainer();
        $collections = $container->get(GetCollectionItems::class);
        $overview = $container->get(GetPlayerCollectionsWithCounts::class);
        $wishes = $container->get(GetWishListItems::class);
        $offers = $container->get(GetSellSwapListItems::class);
        $unsolved = $container->get(GetUnsolvedPuzzles::class);
        $lent = $container->get(GetLentPuzzles::class);
        $borrowed = $container->get(GetBorrowedPuzzles::class);

        $custom = [];
        foreach ($overview->byPlayerIdForViewer(self::OWNER) as $collection) {
            $custom[(string) $collection->collectionId] = $collection->itemCount;
        }

        // Nobody is signed in here: a guest
        $lists = [
            'main collection' => [$collections->byCollectionAndPlayer(null, self::OWNER), $collections->countByCollectionAndPlayer(null, self::OWNER)],
            'main collection in the library' => [$collections->byCollectionAndPlayer(null, self::OWNER), $overview->countSystemCollection(self::OWNER)],
            'collection' => [$collections->byCollectionAndPlayer(self::COLLECTION, self::OWNER), $collections->countByCollectionAndPlayer(self::COLLECTION, self::OWNER)],
            'collection in the library' => [$collections->byCollectionAndPlayer(self::COLLECTION, self::OWNER), $custom[self::COLLECTION] ?? null],
            'wishlist' => [$wishes->byPlayerId(self::OWNER), $wishes->countByPlayerId(self::OWNER)],
            'sell/swap' => [$offers->byPlayerId(self::OWNER), $offers->countByPlayerId(self::OWNER)],
            'unsolved' => [$unsolved->byPlayerId(self::OWNER), $unsolved->countByPlayerId(self::OWNER)],
            'unsolved borrowed' => [$borrowed->unsolvedByHolderId(self::OWNER), $borrowed->countUnsolvedByHolderId(self::OWNER)],
            'lent' => [$lent->byOwnerId(self::OWNER, self::OWNER), $lent->countByOwnerId(self::OWNER)],
            'borrowed' => [$borrowed->byHolderId(self::OWNER, self::OWNER), $borrowed->countByHolderId(self::OWNER)],
        ];

        $this->seedSolves();
        $solved = $container->get(GetPlayerSolvedPuzzles::class);
        $lists['solved'] = [$solved->allByPlayerId(self::OWNER), $solved->countByPlayerId(self::OWNER)];

        foreach ($lists as $name => [$rows, $count]) {
            $ids = array_map(static fn (object $row): string => (string) ($row->puzzleId ?? ''), $rows);
            self::assertContains(self::OPEN, $ids, "No canary: {$name} is empty.");
            self::assertContains(self::PICTURE, $ids, $name);
            self::assertNotContains(self::WHOLE, $ids, $name);
            self::assertSame(count($rows), $count, "{$name}: the number is not that of the rows.");
        }
    }

    public function testAClubsCollectionIsItsTeamsAndLibrariansLikeTheOwners(): void
    {
        $browser = self::createClient();
        $this->seedLists();
        $database = $this->database();
        $database->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);
        $database->executeStatement(
            'INSERT INTO collection_librarian (id, collection_id, player_id, added_at) VALUES (:id, :collection, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'collection' => self::COLLECTION, 'player' => self::LIBRARIAN],
        );
        $counts = [];

        foreach (['guest' => null, 'visitor' => self::VISITOR, 'team' => self::TEAM, 'librarian' => self::LIBRARIAN] as $who => $viewer) {
            $this->signIn($browser, $viewer);
            $this->assertRows($this->page($browser, '/en/collection/' . self::COLLECTION), in_array($who, ['team', 'librarian'], true), true, "a club's collection for {$who}");
            $this->assertRows(CollectionListAnswers::everything($browser, '/en/collection/' . self::COLLECTION, array_keys(self::WORDS)), in_array($who, ['team', 'librarian'], true), true, "what a club's collection fetches for {$who}");

            $this->page($browser, '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG);
            $card = $browser->getCrawler()->filter('[data-org-collection="' . self::COLLECTION . '"]')->text();
            self::assertSame(1, preg_match('/(\d+)$/', trim($card), $match), $card);
            $counts[$who] = (int) $match[1];
        }

        self::assertSame($counts['guest'], $counts['visitor']);
        self::assertSame($counts['guest'] + 1, $counts['team']);
        self::assertSame($counts['guest'] + 1, $counts['librarian']);
    }

    public function testAChosenPersonIsNotTheOwner(): void
    {
        $browser = self::createClient();
        $this->seedLists();
        $this->share('see');

        $this->signIn($browser, self::VISITOR);
        $this->assertRows($this->page($browser, '/en/collection/' . self::COLLECTION), false, true, 'a shared collection');
        $this->assertRows(CollectionListAnswers::everything($browser, '/en/collection/' . self::COLLECTION, array_keys(self::WORDS)), false, true, 'what a shared collection fetches');

        // Outside a request nobody is signed in: the number a chosen person reads is that of anybody but the owner
        $container = self::getContainer();
        $shared = $container->get(GetCollectionsSharedWithViewer::class)->forViewer(self::VISITOR);
        $counts = [];
        foreach ($shared as $collection) {
            $counts[(string) $collection->collectionId] = $collection->itemCount;
        }
        self::assertSame($container->get(GetCollectionItems::class)->countByCollectionAndPlayer(self::COLLECTION, self::OWNER), $counts[self::COLLECTION] ?? null);
    }

    public function testAPersonWhoMayAddPutsAHiddenPuzzleOnAsBefore(): void
    {
        $browser = self::createClient();
        $this->seedPuzzles();
        $this->share('add');

        $this->authenticate($browser, self::VISITOR, ['collections:read', 'collections:write']);
        $browser->request('POST', '/api/v1/me/collections/' . self::COLLECTION . '/items', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['puzzle_id' => self::WHOLE]));

        self::assertResponseStatusCodeSame(201, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(self::WORDS[self::WHOLE][1], (string) $browser->getResponse()->getContent());
    }

    public function testAnOfferOfAHiddenPuzzleIsItsSellersAlone(): void
    {
        $browser = self::createClient();
        $this->seedLists();

        foreach (['a guest' => null, 'another player' => self::VISITOR, 'the seller' => self::OWNER] as $who => $viewer) {
            $this->signIn($browser, $viewer);
            $this->assertRows($this->page($browser, '/en/marketplace?sort=newest'), $viewer === self::OWNER, false, "the marketplace for {$who}");
            $this->assertRows($this->page($browser, '/en/marketplace-offers?sort=newest&offset=0'), $viewer === self::OWNER, false, "the marketplace's next offers for {$who}");
        }

        // The page of one offer, where a buyer writes to the seller
        $this->signIn($browser, self::VISITOR);
        $this->page($browser, '/en/messages/new/offer/' . $this->offerOf(self::OPEN));
        $browser->request('GET', '/en/messages/new/offer/' . $this->offerOf(self::WHOLE));
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(self::WORDS[self::WHOLE][0], (string) $browser->getResponse()->getContent());
    }

    /**
     * A request outlives the moment a round hides its puzzle: both sides keep the request, nobody the puzzle is hidden from
     * reads which one it is - the lender neither (docs/features/wishlist-availability.md "Kept secret after it was asked for").
     */
    public function testABorrowRequestFollowsTheReveal(): void
    {
        $browser = self::createClient();
        $this->seedPuzzles();
        $this->hideInARound();
        $private = $this->seedBorrowRequest(self::LIBRARIAN, owner: self::OWNER);
        $clubs = $this->seedBorrowRequest(self::LIBRARIAN, organization: OrganizationFixture::ORGANIZATION_RIVERBEND);
        // An admin may see the puzzle: as before
        $admins = $this->seedBorrowRequest(self::VISITOR, owner: self::OWNER);

        foreach (
            [
            'who asked' => [self::LIBRARIAN, 'asked', [$private, $clubs], false],
            'the owner' => [self::OWNER, 'received', [$private, $clubs], false],
            'the team' => [self::TEAM, 'received', [$clubs], false],
            'an admin who asked' => [self::VISITOR, 'asked', [$admins], true],
            ] as $who => [$viewer, $tab, $requests, $isShown]
        ) {
            $this->signIn($browser, $viewer);

            foreach (['/en/borrow-requests?tab=' . $tab, ...array_map(static fn (string $id): string => '/en/borrow-requests/' . $id, $requests)] as $url) {
                $content = $this->page($browser, $url);
                $this->assertRows($content, $isShown, false, "{$url} for {$who}");
                self::assertSame($isShown === false, str_contains($content, 'Secret puzzle'), "{$url} for {$who}: the request is not told of.");

                if ($isShown === false) {
                    self::assertStringNotContainsString('numbat-lighthouse-box', $content, "{$url} for {$who}: the picture of a hidden puzzle.");
                }
            }
        }
    }

    /**
     * What somebody asked a seller for, hidden by a round since: the seller reads their own listing as on the marketplace, the
     * buyer reads "Secret puzzle" (docs/features/marketplace/12-listing-requests.md "Kept secret after it was asked for")
     */
    public function testARequestToASellerFollowsTheReveal(): void
    {
        $browser = self::createClient();
        $this->seedPuzzles();
        $this->hideInARound();
        $asked = $this->seedListingRequest(buyer: self::LIBRARIAN, seller: self::OWNER, exchange: false);
        $exchange = $this->seedListingRequest(buyer: self::OWNER, seller: self::TEAM, exchange: true);

        foreach (
            [
            'the buyer' => [self::LIBRARIAN, ['/en/sell-swap-requests', '/en/sell-swap-requests/' . $asked], false],
            'the seller' => [self::OWNER, ['/en/sell-swap-requests?tab=received', '/en/sell-swap-requests/' . $asked], true],
            // What a buyer offers in exchange is the buyer's
            'a seller offered an exchange' => [self::TEAM, ['/en/sell-swap-requests/' . $exchange], false],
            'the buyer who offers it' => [self::OWNER, ['/en/sell-swap-requests/' . $exchange], true],
            ] as $who => [$viewer, $urls, $isShown]
        ) {
            $this->signIn($browser, $viewer);

            foreach ($urls as $url) {
                $content = $this->page($browser, $url);
                $this->assertRows($content, $isShown, false, "{$url} for {$who}");
                self::assertSame($isShown === false, str_contains($content, 'Secret puzzle'), "{$url} for {$who}: the request is not told of.");
            }
        }
    }

    /**
     * "From your wishlist" in the bell (docs/features/quiet-notices.md)
     */
    public function testNoLineOfTheBellIsAboutTheOfferOfAHiddenPuzzle(): void
    {
        $browser = self::createClient();
        $this->seedLists();
        $database = $this->database();
        $database->executeStatement('UPDATE player SET country = NULL WHERE id = ?', [self::VISITOR]);

        foreach (array_keys(self::WORDS) as $puzzle) {
            $database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::VISITOR, 'puzzle_id' => $puzzle, 'added_at' => '2026-01-01 12:00:00']);
            $listing = $database->fetchOne('SELECT id FROM sell_swap_list_item WHERE player_id = ? AND puzzle_id = ?', [self::OWNER, $puzzle]);
            self::assertIsString($listing);
            self::seedToldOffer(self::VISITOR, $listing);
        }

        TestingLogin::asPlayer($browser, self::VISITOR);
        $content = $this->page($browser, '/en/notifications');
        self::assertStringContainsString(self::WORDS[self::OPEN][0], $content, 'No canary.');
        self::assertStringNotContainsString(self::WORDS[self::WHOLE][0], $content);
        self::assertStringNotContainsString(self::WHOLE, $content);
    }

    public function testNoNumberOfOffersCountsAHiddenPuzzle(): void
    {
        self::createClient();
        $this->seedLists();
        $container = self::getContainer();
        $database = $this->database();
        $database->executeStatement("UPDATE player SET sell_swap_list_settings = '{\"currency\": \"EUR\"}' WHERE id = :id", ['id' => self::OWNER]);
        $offers = $container->get(GetSellSwapListItems::class);
        $card = $container->get(GetPuzzleCard::class);
        $market = $container->get(GetMarketplaceListings::class);

        // Nobody is signed in here: a guest
        foreach ([self::OPEN => 1, self::WHOLE => 0] as $puzzle => $expected) {
            self::assertSame($expected, $offers->countByPuzzleId($puzzle));
            self::assertSame($expected, $offers->offersOfPuzzle($puzzle)?->count);
            self::assertCount($expected, $offers->marketplaceOffersByPuzzleId($puzzle));
            self::assertSame($expected, $card->byId($puzzle)->offersCount);
            self::assertSame($expected, $market->count(puzzleId: $puzzle));
            self::assertCount($expected, $market->search(puzzleId: $puzzle));
        }

        self::assertSame($offers->countByPlayerId(self::OWNER), $container->get(GetPlayerCard::class)->byPlayerId(self::OWNER, false)->forSaleCount);
        self::assertSame($market->count(), array_sum(array_column($market->getManufacturersWithActiveListings(), 'listing_count')));

        $sitemap = $container->get(GetPuzzleIdsForSitemap::class)->withMarketplaceOffers();
        self::assertContains(self::OPEN, $sitemap);
        self::assertNotContains(self::WHOLE, $sitemap);
    }

    public function testAnEventsNumbersOfOffersLeaveItOut(): void
    {
        self::createClient();
        $this->seedLists();
        $container = self::getContainer();
        $database = $this->database();
        $database->executeStatement('DELETE FROM sell_swap_list_item WHERE puzzle_id NOT IN (:open, :whole)', ['open' => self::OPEN, 'whole' => self::WHOLE]);
        $event = CompetitionFixture::COMPETITION_WJPC_2024;
        $database->executeStatement(
            'UPDATE competition SET is_online = false, date_from = ' . TestClock::SQL_NOW . " + INTERVAL '30 days', date_to = " . TestClock::SQL_NOW . " + INTERVAL '31 days' WHERE id = :id",
            ['id' => $event],
        );
        $database->executeStatement('DELETE FROM competition_participant WHERE player_id = :player', ['player' => self::OWNER]);
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, player_id, connected_at) VALUES (:id, 'Seller', :event, :player, " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'event' => $event, 'player' => self::OWNER],
        );

        self::assertSame(1, $container->get(GetEventOffers::class)->summary($event, null)->askCount);

        $asked = [];
        foreach ($container->get(GetEventsWithSellersGoing::class)->load() as $choice) {
            $asked[$choice->event->competitionId] = $choice->askCount;
        }
        self::assertSame(1, $asked[$event] ?? null);
    }

    /**
     * The card on the phone's lock screen (docs/features/mobile-apps/lock-screen.md): whoever holds the phone reads it, so there
     * not even the owner's stopwatch names a puzzle a competition keeps hidden - in what the page hands the app and in a push.
     * (One hidden by hand is no secret of a competition, its box link shows it to everybody: SecretPuzzleAccess.)
     */
    public function testTheLockScreenNamesAHiddenPuzzleToNobody(): void
    {
        $browser = self::createClient();
        $this->seedPuzzles();
        $this->hideInARound();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $entityManager->find(Player::class, self::OWNER);
        self::assertNotNull($owner);
        $stopwatches = [];

        foreach ([self::OPEN, self::WHOLE] as $puzzleId) {
            $stopwatch = new Stopwatch(Uuid::uuid7(), $owner, $entityManager->find(Puzzle::class, $puzzleId));
            $stopwatch->start(TestClock::now()->modify('-20 minutes'));
            $entityManager->persist($stopwatch);
            $stopwatches[$puzzleId] = $stopwatch->id->toString();
        }
        $entityManager->flush();

        $this->signIn($browser, self::OWNER);

        foreach ($stopwatches as $puzzleId => $stopwatchId) {
            $browser->request('GET', '/en/stopwatch/' . $stopwatchId, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [live-card]']);
            self::assertResponseIsSuccessful();
            $handed = $browser->getCrawler()->filter('[data-controller~="native-live-card"]')->each(static fn (Crawler $element): string => $element->outerHtml());
            self::assertNotSame([], $handed);
            $push = (string) json_encode(self::getContainer()->get(StopwatchCards::class)->push($stopwatchId, self::OWNER, 'en', 2, false));

            foreach (['the page' => implode('', $handed), 'a push' => $push] as $where => $said) {
                self::assertStringNotContainsString(self::WORDS[self::WHOLE][0], $said, $where);
            }
            self::assertSame($puzzleId === self::OPEN, str_contains($push, self::WORDS[self::OPEN][0]), 'the control');
        }
    }

    /**
     * The card of a competition round is read by the whole hall: it never names what is solved there, revealed or not
     */
    public function testTheCardOfARoundNamesNoPuzzle(): void
    {
        self::createClient();
        $this->seedPuzzles();
        $this->hideInARound();
        $this->database()->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = ? WHERE id = ?", [TestClock::now()->format('Y-m-d H:i:s'), CompetitionRoundFixture::ROUND_WJPC_FINAL]);
        $getRoundCard = self::getContainer()->get(GetRoundCard::class);
        $facts = $getRoundCard->facts(CompetitionRoundFixture::ROUND_WJPC_FINAL);
        $people = $getRoundCard->people(CompetitionRoundFixture::ROUND_WJPC_FINAL);
        self::assertNotNull($facts);
        self::assertNotSame([], $people);

        foreach ($people as $person) {
            $card = self::getContainer()->get(RoundCards::class)->compose($facts, $person, null, 1);
            self::assertNotNull($card);
            self::assertStringNotContainsString(self::WORDS[self::WHOLE][0], (string) json_encode($card));
        }
    }

    private function hideInARound(): void
    {
        // Only in this round: the fixtures have it at an event of the owner too, and organisers see their puzzles
        $this->database()->executeStatement('DELETE FROM competition_round_puzzle WHERE puzzle_id = :puzzle', ['puzzle' => self::WHOLE]);
        $this->database()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'puzzle' => self::WHOLE],
        );
    }

    private function seedListingRequest(string $buyer, string $seller, bool $exchange): string
    {
        $id = Uuid::uuid7()->toString();
        $who = ['buyer_id' => $buyer, 'seller_id' => $seller];
        $listing = ['listing_type' => 'both', 'condition' => 'like_new'];
        $this->database()->insert('listing_request', ['id' => $id, 'send_id' => Uuid::uuid7()->toString(), 'created_at' => '2026-01-01 12:00:00', 'expires_at' => '2099-01-01 12:00:00', ...$who]);

        foreach (array_keys(self::WORDS) as $puzzle) {
            $row = ['id' => Uuid::uuid7()->toString(), 'request_id' => $id, 'puzzle_id' => $puzzle, ...$listing];

            if ($exchange) {
                $this->database()->insert('listing_request_offer', $row);
            } else {
                $this->database()->insert('listing_request_item', [...$row, 'status' => 'waiting', ...$who]);
            }
        }

        return $id;
    }

    private function seedBorrowRequest(string $asker, null|string $owner = null, null|string $organization = null): string
    {
        $id = Uuid::uuid7()->toString();
        $who = ['asker_id' => $asker, 'owner_id' => $owner, 'organization_id' => $organization];
        $this->database()->insert('borrow_request', ['id' => $id, 'send_id' => Uuid::uuid7()->toString(), 'created_at' => '2026-01-01 12:00:00', 'expires_at' => '2099-01-01 12:00:00', ...$who]);

        foreach (array_keys(self::WORDS) as $puzzle) {
            $this->database()->insert('borrow_request_item', ['id' => Uuid::uuid7()->toString(), 'request_id' => $id, 'puzzle_id' => $puzzle, 'status' => 'waiting', ...$who]);
        }

        $this->database()->executeStatement("UPDATE puzzle SET image = 'numbat-lighthouse-box.jpg' WHERE id = :id", ['id' => self::WHOLE]);

        return $id;
    }

    private function offerOf(string $puzzle): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM sell_swap_list_item WHERE puzzle_id = :puzzle', ['puzzle' => $puzzle]);
        self::assertIsString($id);

        return $id;
    }

    private function assertRows(string $content, bool $wholeIsShown, bool $withCodes, string $where): void
    {
        foreach (self::WORDS as $puzzle => [$name, $ean, $code]) {
            $isShown = $puzzle !== self::WHOLE || $wholeIsShown;

            if ($isShown) {
                self::assertStringContainsString($name, $content, "{$where}: the row is missing.");
            } else {
                self::assertStringNotContainsString($name, $content, "{$where}: tells the name of a hidden puzzle.");
                self::assertStringNotContainsString($puzzle, $content, "{$where}: tells the id of a hidden puzzle.");
            }

            foreach ([$ean, strtolower($code)] as $secret) {
                if ($puzzle === self::OPEN && $withCodes) {
                    self::assertStringContainsString($secret, strtolower($content), "No canary: {$where} holds no codes at all.");
                } elseif ($puzzle !== self::OPEN) {
                    self::assertStringNotContainsString($secret, strtolower($content), "{$where}: tells a code of a puzzle kept hidden.");
                }
            }
        }
    }

    private function share(string $level): void
    {
        $database = $this->database();
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::COLLECTION]);
        $database->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at, level) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ', :level)',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => self::COLLECTION, 'viewer' => self::VISITOR, 'level' => $level],
        );
    }

    private function seedPuzzles(): void
    {
        $database = $this->database();

        foreach (self::WORDS as $puzzle => [$name, $ean, $code]) {
            $database->executeStatement(
                'UPDATE puzzle SET name = :name, search_names = :names, ean = :ean, identification_number = :code, search_codes = :codes, hide_until = :until, hide_image_until = :imageUntil WHERE id = :id',
                [
                    'id' => $puzzle,
                    'name' => $name,
                    'names' => strtolower($name),
                    'ean' => $ean,
                    'code' => $code,
                    'codes' => PuzzleSearchKeys::codes($ean, $code),
                    'until' => $puzzle === self::WHOLE ? '2099-01-01 00:00:00' : null,
                    'imageUntil' => $puzzle === self::PICTURE ? '2099-01-01 00:00:00' : null,
                ],
            );
            $database->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzle_id = :id', ['id' => $puzzle]);

            foreach (['collection_item', 'wish_list_item', 'sell_swap_list_item', 'lent_puzzle'] as $table) {
                $database->executeStatement("DELETE FROM {$table} WHERE puzzle_id = :id", ['id' => $puzzle]);
            }
        }

        $database->executeStatement(
            "UPDATE player SET puzzle_collection_visibility = 'public', unsolved_puzzles_visibility = 'public', wish_list_visibility = 'public', lend_borrow_list_visibility = 'public', solved_puzzles_visibility = 'public' WHERE id = :id",
            ['id' => self::OWNER],
        );
        $database->executeStatement("UPDATE collection SET visibility = 'public' WHERE id = :id", ['id' => self::COLLECTION]);
    }

    private function seedLists(): void
    {
        $this->seedPuzzles();
        $database = $this->database();

        foreach (array_keys(self::WORDS) as $puzzle) {
            foreach ([null, self::COLLECTION] as $collection) {
                $database->insert('collection_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::OWNER, 'collection_id' => $collection, 'puzzle_id' => $puzzle, 'added_at' => '2026-01-01 12:00:00']);
            }

            $database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::OWNER, 'puzzle_id' => $puzzle, 'added_at' => '2026-01-01 12:00:00']);
            $database->insert('sell_swap_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::OWNER, 'puzzle_id' => $puzzle, 'added_at' => '2098-01-01 12:00:00', 'listing_type' => 'both', 'condition' => 'like_new', 'price' => 17, 'published_on_marketplace' => 1]);
            $database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'owner_player_id' => self::OWNER, 'current_holder_name' => 'Somebody', 'puzzle_id' => $puzzle, 'lent_at' => '2026-01-01 12:00:00']);
            $database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'owner_name' => 'Somebody', 'current_holder_player_id' => self::OWNER, 'puzzle_id' => $puzzle, 'lent_at' => '2026-01-01 12:00:00']);
        }
    }

    private function seedSolves(): void
    {
        foreach (array_keys(self::WORDS) as $puzzle) {
            $this->database()->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (:id, :player, :puzzle, 7200, '2026-01-01 12:00:00', '2026-01-01 12:00:00', true)",
                ['id' => Uuid::uuid7()->toString(), 'player' => self::OWNER, 'puzzle' => $puzzle],
            );
        }
    }

    private function signIn(KernelBrowser $browser, null|string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }
    }

    /**
     * @param list<non-empty-string> $scopes
     */
    private function authenticate(KernelBrowser $browser, string $playerId, array $scopes = ['collections:read']): void
    {
        $browser->setServerParameters([]);
        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $playerId, $scopes));
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
