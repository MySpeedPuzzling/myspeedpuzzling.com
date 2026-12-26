<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FilterPill;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The marketplace's filters as pills and one sheet (docs/design-system/filters.md)
 */
final class MarketplaceListingFiltersTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testAPillIsTakenAwayAloneAndClearAllKeepsTheSearchAndTheOrder(): void
    {
        $component = $this->listing($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE), [
            'search' => 'Puzzle',
            'sort' => 'price_asc',
            'manufacturer' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'piecesMin' => 495,
            'piecesMax' => 505,
            'priceMin' => 5.5,
            'priceMax' => 80.0,
            'condition' => 'like_new',
            'listingType' => 'sell',
            'sellerCountry' => 'cz',
            'difficulty' => ['2', '5'],
        ]);

        $crawler = $component->render()->crawler();
        self::assertSame(
            ['500 pieces', 'Ravensburger', 'Price 5.50 - 80', 'Like New', 'cz', 'Sell', 'Easy', 'Hard'],
            array_map(static fn (string $words): string => $words === 'Czechia' || $words === 'Czech Republic' ? 'cz' : $words, $this->chosenWords($crawler)),
        );
        self::assertSame('8', $crawler->filter('.filter-pill-count')->text());
        self::assertCount(1, $crawler->filter('#filter-country-on .fi-cz'));
        // The long ones say it in their line too
        self::assertSame('Ravensburger', $crawler->filter('[data-filter-part="brand"] .filter-line-value--on')->text());

        $component->call('removeFilter', ['filter' => 'difficulty', 'value' => '2']);
        $component->call('removeFilter', ['filter' => 'price']);
        $component->call('removeFilter', ['filter' => 'country']);
        self::assertSame(['pieces', 'brand', 'condition', 'offer', 'difficulty'], $this->activeKeys($component));

        $component->call('clearFilters');
        $listing = $this->listingOf($component);
        self::assertSame([], $listing->getActiveFilters());
        self::assertSame('Puzzle', $listing->search);
        self::assertSame('price_asc', $listing->sort);

        $crawler = $component->render()->crawler();
        self::assertCount(0, $crawler->filter('.filter-pill-count'));
        self::assertNotNull($crawler->filter('#marketplace-pieces-any')->attr('checked'));
        self::assertNotNull($crawler->filter('#marketplace-offer-any')->attr('checked'));
        self::assertNotNull($crawler->filter('.filter-sheet-foot [data-live-action-param="clearFilters"]')->attr('disabled'));
    }

    public function testYesAndNoFiltersArePillsOfTheSignedIn(): void
    {
        $component = $this->listing($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE));

        $pills = array_map(static fn (FilterPill $pill): string => $pill->key, $this->listingOf($component)->getFilterPills());
        self::assertSame(['wishlist', 'ship', 'pieces', 'brand', 'price'], array_slice($pills, 0, 5), 'the own ones first');
        self::assertSame($pills, $component->render()->crawler()->filter('[data-filter-part]')->extract(['data-filter-part']), 'the sheet has the order of the pills');
        self::assertNotContains('mine', $pills, '"Manage my offers" beside the title does it for members');

        $component->call('toggleFilter', ['filter' => 'wishlist']);
        self::assertSame(['wishlist'], $this->activeKeys($component));
        $crawler = $component->render()->crawler();
        self::assertNotNull($crawler->filter('#onMyWishlistFilter')->attr('checked'));
        self::assertCount(0, $crawler->filter('#myOffersFilter'));

        self::ensureKernelShutdown();
        $crawler = $this->listing(self::createClient(), ['onMyWishlist' => true, 'myOffers' => true])->render()->crawler();
        self::assertCount(0, $crawler->filter('#onMyWishlistFilter, #myOffersFilter, .filter-pill-count'));
        // Without a country there is nothing to switch, only where to set it
        self::assertCount(1, $crawler->filter('.filter-part-note a'));
    }

    /**
     * "Manage my offers" is locked without a membership, so the filter stays there; an old address of a member's shows every offer
     */
    public function testOwnOffersAreAFilterOnlyWithoutAMembership(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $component = $this->listing($browser);
        $all = $this->cards($component->render()->crawler())->count();
        $component->call('toggleFilter', ['filter' => 'mine']);
        self::assertSame(['mine'], $this->activeKeys($component));
        self::assertNotNull($component->render()->crawler()->filter('#myOffersFilter')->attr('checked'));

        self::ensureKernelShutdown();
        $component = $this->listing($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE), ['myOffers' => true]);
        self::assertCount($all, $this->cards($component->render()->crawler()));
        self::assertSame([], $this->activeKeys($component));
    }

    /**
     * How to ask several sellers at once stands under the offers, for those who can tick them
     */
    public function testTheLineAboutTickingStandsUnderTheOffers(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(1, $this->listing($browser)->render()->crawler()->filter('.offer-grid')->closest('.ls-list')?->nextAll()->filter('[data-testid="marketplace-tick-hint"]') ?? []);
        self::assertCount(0, $this->listing($browser, ['search' => 'Zyxwvut'])->render()->crawler()->filter('[data-testid="marketplace-tick-hint"]'));

        // One offer alone is nothing to tick together
        $offers = $this->listing($browser)->render()->crawler()->filter('.offer-name')->each(static fn (Crawler $name): string => $name->text());
        $single = array_find(array_unique($offers), fn (string $name): bool => $this->cards($this->listing($browser, ['search' => $name])->render()->crawler())->count() === 1);
        self::assertIsString($single);
        self::assertCount(0, $this->listing($browser, ['search' => $single])->render()->crawler()->filter('[data-testid="marketplace-tick-hint"]'));

        self::ensureKernelShutdown();
        self::assertCount(0, $this->listing(self::createClient())->render()->crawler()->filter('[data-testid="marketplace-tick-hint"]'));
    }

    /**
     * An address that names what is not there shows every offer instead of an empty page without a reason
     */
    public function testWhatTheChoicesDoNotKnowIsDropped(): void
    {
        $browser = self::createClient();
        $all = $this->cards($this->listing($browser)->render()->crawler())->count();

        $component = $this->listing($browser, [
            // No choice any more: Sell and Swap both find these offers
            'listingType' => 'both',
            'condition' => 'nonsense',
            'sellerCountry' => 'zz',
            'manufacturer' => '018d0000-0000-0000-0000-00000000ffff',
        ]);

        self::assertCount($all, $this->cards($component->render()->crawler()));
        self::assertSame([], $this->activeKeys($component));
    }

    public function testUnderAnEventTheShippingFiltersAreNoPills(): void
    {
        $component = $this->listing($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE), [
            'event' => MarketplaceEventFixture::COMPETITION_SWAP_FAIR,
            'sellerCountry' => 'cz',
            'shipToMyCountry' => true,
        ]);

        self::assertSame(['event'], $this->activeKeys($component));

        $component->call('removeFilter', ['filter' => 'event']);
        self::assertSame('', $this->listingOf($component)->event);
        self::assertContains('country', $this->activeKeys($component));
    }

    public function testNothingFoundOffersOneWayBack(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->listing($browser, ['piecesMin' => 7001, 'piecesMax' => 7002])->render()->crawler();
        self::assertSame('No offer fits this filter', $crawler->filter('.nothing-here-title')->text());
        self::assertSame('Clear all', $crawler->filter('button.nothing-here-button[data-live-action-param="clearFilters"]')->text());
        self::assertCount(1, $crawler->filter('.filter-clear'), 'only the one of the sheet');

        $crawler = $this->listing($browser, ['search' => 'Zyxwvut'])->render()->crawler();
        self::assertSame('Nothing found for “Zyxwvut”', $crawler->filter('.nothing-here-title')->text());
        self::assertSame('Clear the search', $crawler->filter('button.nothing-here-button')->text());
        self::assertSame($crawler->filter('input[type="search"]')->attr('id'), $crawler->filter('button.nothing-here-button')->attr('data-search-field-for-value'));

        $crawler = $this->listing($browser, ['search' => 'Zyxwvut', 'condition' => 'like_new'])->render()->crawler();
        self::assertSame(['Clear all', 'Clear the search'], $crawler->filter('.nothing-here-words button')->each(static fn (Crawler $button): string => $button->text()));

        // One puzzle nobody offers: "Show all" stands above it already
        $crawler = $this->listing($browser, ['puzzleId' => PuzzleFixture::PUZZLE_9000])->render()->crawler();
        self::assertSame('Nobody offers this puzzle right now', $crawler->filter('.nothing-here-title')->text());
        self::assertCount(0, $crawler->filter('.nothing-here-words :is(a, button)'));
    }

    public function testNothingFromTheWishlistLeadsToTheWishlist(): void
    {
        // A signed-in puzzler with an empty wish list
        $crawler = $this->listing($this->signedIn(PlayerFixture::PLAYER_ADMIN), ['onMyWishlist' => true])->render()->crawler();

        self::assertSame('None of your wishlist puzzles are offered right now', $crawler->filter('.nothing-here-title')->text());
        self::assertSame('Clear all', $crawler->filter('button.nothing-here-button')->text());
        self::assertSame('Go to my wishlist', $crawler->filter('a.nothing-here-quiet')->text());
    }

    public function testRelevanceIsAnOrderOnlyWhileSomethingIsSearched(): void
    {
        $component = $this->listing(self::createClient());
        self::assertArrayNotHasKey('relevance', $this->listingOf($component)->getSortOptions());

        $component->set('search', 'Puzzle');
        $component->call('changeSort', ['sort' => 'relevance']);
        self::assertSame('Relevance', $component->render()->crawler()->filter('.filter-sort-words')->text());
    }

    /**
     * @return list<string>
     */
    private function chosenWords(Crawler $crawler): array
    {
        return $crawler->filter('.filter-pill--chosen .filter-pill-words')->each(static fn (Crawler $words): string => $words->text());
    }

    /**
     * @return list<string>
     */
    private function activeKeys(TestLiveComponent $component): array
    {
        return array_map(static fn (FilterPill $pill): string => $pill->key, $this->listingOf($component)->getActiveFilters());
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function listing(KernelBrowser $browser, array $data = []): TestLiveComponent
    {
        $component = $this->createLiveComponent('MarketplaceListing', $data, $browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function listingOf(TestLiveComponent $component): MarketplaceListing
    {
        $listing = $component->component();
        self::assertInstanceOf(MarketplaceListing::class, $listing);

        return $listing;
    }

    private function cards(Crawler $crawler): Crawler
    {
        return $crawler->filter('[id^="marketplace-listing-"]');
    }
}
