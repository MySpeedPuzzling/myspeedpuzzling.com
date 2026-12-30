<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleToWishList;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\RemovePuzzleFromCollection;
use SpeedPuzzling\Web\Message\RemovePuzzleFromWishList;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromCollection;
use SpeedPuzzling\Web\Query\GetHomeFeedRows;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\MarketplaceListingItem;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedQuery;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A collection of the type Wishlist (docs/features/collections/types-and-look.md "The Wishlist type"): its open puzzles are
 * wishes like those on the built-in wishlist - none of these is on that one. The owner sees offers and who could lend, and
 * asks from it; whoever else may see the collection sees the open wishes alone.
 */
final class WishlistCollectionTest extends WebTestCase
{
    use BorrowSeeding;
    use QueryCountAssertions;

    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $browser;
    private string $wisher;
    private string $friend;
    private string $wishes;
    private string $lighthouse;
    private string $gotIt;
    private string $listing;
    private string $listingOfGotIt;

    protected function setUp(): void
    {
        $this->browser = self::createClient();

        // Asking is free: the wisher has no membership
        $this->wisher = $this->seedPlayer('Jana', country: 'cz', userId: 'test|wisher');
        $this->friend = $this->seedPlayer('Anna', userId: 'test|friend');
        $this->seedFavorite($this->wisher, $this->friend);
        $this->seedCollectionVisibility($this->friend, true);

        $this->wishes = $this->seedCustomCollection($this->wisher, false);
        $this->database()->update('collection', ['type' => 'wishlist', 'visibility' => 'shared', 'name' => 'For my birthday'], ['id' => $this->wishes]);

        $this->lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk');
        $this->gotIt = $this->seedPuzzle(1000, 'Harbour at Dawn');

        foreach ([$this->lighthouse, $this->gotIt] as $puzzle) {
            $this->seedOwned($this->wisher, $puzzle, $this->wishes);
            $this->seedOwned($this->friend, $puzzle);
        }

        $this->database()->update('collection_item', ['done_at' => TestClock::sqlParameter()], ['collection_id' => $this->wishes, 'puzzle_id' => $this->gotIt]);

        $seller = $this->seedPlayer('Seller');
        $this->listing = $this->seedListing($seller, $this->lighthouse, shipsTo: ['cz']);
        $this->listingOfGotIt = $this->seedListing($seller, $this->gotIt, shipsTo: ['cz']);
    }

    public function testTheOwnerSeesOffersAndWhoCouldLendAndAsks(): void
    {
        TestingLogin::asPlayer($this->browser, $this->wisher);
        // "Confirm your e-mail" would go before the offers
        $this->database()->executeStatement('UPDATE user_account SET email_verified_at = registered_at WHERE user_id = :user', ['user' => 'test|wisher']);
        $crawler = $this->browser->request('GET', '/en/collection/' . $this->wishes);
        self::assertResponseIsSuccessful();

        $card = $crawler->filter('#library-collection-' . $this->lighthouse);
        self::assertStringContainsString('1 offer', $card->text());
        self::assertStringContainsString('Ships to you', $card->text());
        self::assertStringContainsString('Anna has it', $card->text());
        self::assertSame('1', $card->attr('data-favorites'));
        self::assertStringNotContainsString('On wishlist', $card->text(), 'Every card here is wished for');
        self::assertStringContainsString('1 of 1 puzzles on this list', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('#library-collection-' . $this->gotIt));

        // Waits hidden until a filter leaves nothing (collection_filter_controller.js)
        self::assertCount(3, $crawler->filter('.hidden[data-collection-filter-target="noResults"] .nothing-here'));

        self::assertCount(1, $crawler->filter('[data-testid="wishlist-offers"]'));
        self::assertSame('1', $crawler->filter('.page-head-buttons > [data-testid="ask-to-borrow"]:first-child .page-head-count')->text());
        self::assertStringStartsWith('People you follow could lend you 1 puzzle from this list.', $crawler->filter('[data-testid="ask-to-borrow-line"]')->text());
        // Free: the only thing to do with the ticked ones is to ask
        self::assertCount(1, $crawler->filter('[data-collection-selection-target="checkbox"]'));
        self::assertSame(['/en/borrow-requests/ask'], $crawler->filter('.collection-selection-bar button[formaction]')->extract(['formaction']));

        // The sheet takes the wish and nothing else of what was sent - once, though it is on the built-in wishlist as well
        $this->seedWished($this->wisher, $this->lighthouse);
        $sheet = $this->browser->request('POST', '/en/borrow-requests/ask', ['_token' => 'csrf-token', 'puzzleIds' => [$this->lighthouse, $this->gotIt]], server: self::FRAME);
        self::assertResponseIsSuccessful();
        // (the chip, and its template for moving it to somebody else)
        self::assertSame([$this->lighthouse], array_values(array_unique($sheet->filter('input[name="assignments[' . $this->friend . '][]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')))));
        self::assertStringContainsString('Lighthouse at Dusk', $sheet->text());
        self::assertStringNotContainsString('Harbour at Dawn', $sheet->text());

        // The handler checks again what the friend has and shows (asking for it takes no wish: wishlist-availability.md
        // "From a favorite's collection")
        $notTheirs = $this->seedPuzzle(500, 'Not in their collection');
        $this->seedWished($this->wisher, $notTheirs);
        $this->browser->request('POST', '/en/borrow-requests/send', [
            '_token' => 'csrf-token',
            'sendId' => Uuid::uuid7()->toString(),
            'assignments' => [$this->friend => [$this->lighthouse, $notTheirs]],
        ], server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('action="refresh" scroll="preserve"', (string) $this->browser->getResponse()->getContent());
        self::assertSame([$this->lighthouse], $this->database()->fetchFirstColumn(
            'SELECT item.puzzle_id FROM borrow_request_item item JOIN borrow_request request ON request.id = item.request_id WHERE request.asker_id = :wisher',
            ['wisher' => $this->wisher],
        ));
        self::assertStringContainsString('Asked Anna · waiting', $this->browser->request('GET', '/en/collection/' . $this->wishes)->filter('#library-collection-' . $this->lighthouse)->text());
    }

    public function testAPillSaysHowManyPuzzlesItWouldLeave(): void
    {
        // Pills are there from four puzzles on
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->seedOwned($this->wisher, $this->seedPuzzle(1000, 'Nobody Offers ' . $name), $this->wishes);
        }

        TestingLogin::asPlayer($this->browser, $this->wisher);
        $crawler = $this->browser->request('GET', '/en/collection/' . $this->wishes);
        self::assertResponseIsSuccessful();

        foreach (['offers', 'ships', 'favorites'] as $key) {
            self::assertSame('1', $crawler->filter('.filter-bar > [data-filter-pill="' . $key . '"] .filter-pill-n')->first()->text(), $key);
        }
    }

    public function testAChosenPersonSeesTheOpenWishesAndNothingElse(): void
    {
        TestingLogin::asPlayer($this->browser, $this->friend);
        $this->browser->request('GET', '/en/collection/' . $this->wishes);
        self::assertStringNotContainsString('Lighthouse at Dusk', (string) $this->browser->getResponse()->getContent(), 'Not chosen yet');

        $this->database()->insert('collection_viewer', ['id' => Uuid::uuid7()->toString(), 'owner_id' => $this->wisher, 'collection_id' => $this->wishes, 'viewer_id' => $this->friend, 'added_at' => TestClock::sqlParameter()]);
        // Asked somebody for it, and on the owner's private wishlist as well - not the friend's business either
        $lender = $this->seedPlayer('Petra', userId: 'test|lender');
        $this->seedFavorite($this->wisher, $lender);
        $this->seedCollectionVisibility($lender, true);
        $this->seedOwned($lender, $this->lighthouse);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $this->wisher, [$lender => [$this->lighthouse]]));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :wisher', ['wisher' => $this->wisher]));
        $this->seedWished($this->wisher, $this->lighthouse);
        $crawler = $this->browser->request('GET', '/en/collection/' . $this->wishes);
        self::assertResponseIsSuccessful();

        $content = (string) $this->browser->getResponse()->getContent();
        self::assertCount(1, $crawler->filter('#library-collection-' . $this->lighthouse));

        foreach ([$this->gotIt, 'Harbour at Dawn', '1 offer', 'has it', 'data-offers', 'data-favorites', '/en/borrow-requests/ask', 'collection-done-section', 'Got it', 'Asked ', 'Petra', '/en/borrow-requests/', 'On wishlist', 'data-collection-selection-target'] as $ownersOnly) {
            self::assertStringNotContainsString($ownersOnly, $content);
        }
    }

    /**
     * The built-in wishlist has a visibility of its own: what is only on a collection never shows up there.
     */
    public function testTheCollectionIsNoPartOfTheBuiltInWishlist(): void
    {
        $onBoth = $this->seedPuzzle(500, 'Night Garden');
        $this->seedWished($this->wisher, $onBoth);
        $this->database()->update('player', ['wish_list_visibility' => 'public'], ['id' => $this->wisher]);

        foreach ([$this->friend, $this->wisher] as $viewer) {
            TestingLogin::asPlayer($this->browser, $viewer);
            $content = (string) $this->browser->request('GET', '/en/wish-list/' . $this->wisher)->html();
            self::assertStringContainsString('Night Garden', $content);
            self::assertStringNotContainsString('Lighthouse at Dusk', $content);
        }
    }

    public function testAddingAndRemovingOnOneNeverChangesTheOther(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $tulips = $this->seedPuzzle(500, 'Field of Tulips');
        // [on the built-in wishlist, open in the Wishlist collection]
        $places = fn (): array => [
            $this->database()->fetchOne('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => $this->wisher, 'puzzle' => $tulips]),
            $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :list AND puzzle_id = :puzzle AND done_at IS NULL', ['list' => $this->wishes, 'puzzle' => $tulips]),
        ];

        // Set to leave the wishlist once the player has it: wishing for it somewhere else is not having it
        $bus->dispatch(new AddPuzzleToWishList($this->wisher, $tulips, removeOnCollectionAdd: true));
        self::assertSame([1, 0], $places());
        $bus->dispatch(new AddPuzzleToCollection($this->wisher, $tulips, $this->wishes, null));
        self::assertSame([1, 1], $places());

        $bus->dispatch(new RemovePuzzleFromWishList($this->wisher, $tulips));
        self::assertSame([0, 1], $places());
        $bus->dispatch(new AddPuzzleToWishList($this->wisher, $tulips, removeOnCollectionAdd: true));
        self::assertSame([1, 1], $places());

        $bus->dispatch(new RemovePuzzleFromCollection($this->wisher, $tulips, $this->wishes));
        self::assertSame([1, 0], $places());
        $bus->dispatch(new AddPuzzleToCollection($this->wisher, $tulips, $this->wishes, null));
        $bus->dispatch(new RemovePuzzlesFromCollection($this->wisher, [$tulips], $this->wishes));
        self::assertSame([1, 0], $places());
    }

    public function testTheMarketplaceAndHomeKnowTheWish(): void
    {
        $matches = fn (): array => [$this->filtered(), $this->labelled(), $this->inTheFeed()];

        self::assertSame([[$this->listing], [$this->listing], [$this->listing]], $matches());

        // On the wishlist too, and in a second collection: one wish, one listing
        $this->seedWished($this->wisher, $this->lighthouse);
        $second = $this->seedCustomCollection($this->wisher, false);
        $this->database()->update('collection', ['type' => 'wishlist'], ['id' => $second]);
        $this->seedOwned($this->wisher, $this->lighthouse, $second);
        self::assertSame([[$this->listing], [$this->listing], [$this->listing]], $matches());

        // Any other list is no wish
        $this->database()->delete('wish_list_item', ['player_id' => $this->wisher]);
        $this->database()->update('collection', ['type' => 'ordered'], ['player_id' => $this->wisher]);
        self::assertSame([[], [], []], $matches());
    }

    public function testTheOwnersPageCostsTheSameHoweverManyWishes(): void
    {
        TestingLogin::asPlayer($this->browser, $this->wisher);
        // Two at least: a single puzzle asks for no box (GetPuzzleBoxes::fullAmong())
        $this->seedOwned($this->wisher, $this->seedPuzzle(500, 'Wish 0'), $this->wishes);
        $this->browser->request('GET', '/en/collection/' . $this->wishes);
        $few = $this->statements();

        foreach (range(1, 12) as $number) {
            $puzzle = $this->seedPuzzle(500, 'Wish ' . $number);
            $this->seedOwned($this->wisher, $puzzle, $this->wishes);
            $this->seedOwned($this->friend, $puzzle);
        }

        self::assertSame($few, $this->statements());

        // Offers, who could lend, the open asks, organizations they follow: four - and none of them on any other list
        $this->database()->update('collection', ['type' => 'ordered'], ['id' => $this->wishes]);
        self::assertSame($few - 4, $this->statements());
    }

    private function statements(): int
    {
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', '/en/collection/' . $this->wishes);
        self::assertResponseIsSuccessful();

        return $this->queryCount($this->browser);
    }

    /**
     * @return list<string> "On my wishlist", its count the same
     */
    private function filtered(): array
    {
        $listings = self::getContainer()->get(GetMarketplaceListings::class);
        $found = array_map(static fn (MarketplaceListingItem $item): string => $item->itemId, $listings->search(wishlistPlayerId: $this->wisher, viewerId: $this->wisher));
        self::assertSame(count($found), $listings->countParts(wishlistPlayerId: $this->wisher)->total);

        return array_values($found);
    }

    /**
     * @return list<string> "On your wishlist" on the cards of the two listings
     */
    private function labelled(): array
    {
        $labelled = array_filter(
            self::getContainer()->get(GetMarketplaceListings::class)->search(searchTerm: 'at D', viewerId: $this->wisher, limit: 100),
            static fn (MarketplaceListingItem $item): bool => $item->onViewerWishlist,
        );

        return array_values(array_map(static fn (MarketplaceListingItem $item): string => $item->itemId, $labelled));
    }

    /**
     * @return list<string> the listings among Home's All feed: only wished puzzles
     */
    private function inTheFeed(): array
    {
        foreach ([$this->listing, $this->listingOfGotIt] as $listing) {
            $this->database()->executeStatement(
                "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, participant_ids, facts, created_at, listing_id, actor_id)
                SELECT gen_uuid_v7(), 'listing', 'listing:' || ssli.id, " . TestClock::SQL_NOW . ", '[]', '{}', " . TestClock::SQL_NOW . ', ssli.id, ssli.player_id
                FROM sell_swap_list_item ssli
                WHERE ssli.id = :id AND NOT EXISTS (SELECT 1 FROM feed_event fe WHERE fe.listing_id = ssli.id)',
                ['id' => $listing],
            );
        }

        $rows = self::getContainer()->get(GetHomeFeedRows::class)->page(new FeedQuery($this->wisher, 'cz', [], FeedChip::All, new FeedPreferences(), null, null, TestClock::now()->modify('-1 day'), 100));
        $listings = array_filter($rows, static fn (FeedRow $row): bool => $row->listingId !== null);

        foreach ($listings as $row) {
            self::assertTrue($row->onWishlist);
        }

        return array_values(array_map(static fn (FeedRow $row): string => (string) $row->listingId, $listings));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
