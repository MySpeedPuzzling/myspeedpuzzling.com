<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LinksPuzzleArtists;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Every surface that filters or searches by artist (docs/features/artists/README.md "P5"): /puzzle (+ its load-more
 * endpoint and the public options endpoint), the puzzle lists (data-artists for the client-side filter), the
 * marketplace, the profile results and the header search. ArtistFixture: PUZZLE_4000 by Clara Brushwood + Milo
 * Inkwell; Ondřej Paletka has no puzzle.
 */
final class ArtistFilterSurfacesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LinksPuzzleArtists;

    public function testThePuzzleListFiltersByArtistAndNamesIt(): void
    {
        $client = self::createClient();
        $component = $this->createLiveComponent('PuzzleSearch', ['artistId' => ArtistFixture::ARTIST_CLARA], $client);
        $component->setRouteLocale('en');

        // A filtered deep link loads on the deferred live render
        $crawler = new Crawler($component->refresh()->render()->toString());

        self::assertSame([PuzzleFixture::PUZZLE_4000], $this->listedPuzzleIds($crawler));
        $selected = $crawler->filter('#puzzle-search-artist option[selected]');
        self::assertSame(ArtistFixture::ARTIST_CLARA, $selected->attr('value'));
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, trim($selected->text()));
        self::assertSame('/-/artists/filter-options', $crawler->filter('#puzzle-search-artist')->attr('data-tomselect-sync-search-url-value'));

        $puzzleSearch = $component->component();
        self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);
        self::assertSame(ArtistFixture::ARTIST_CLARA, $puzzleSearch->artistId);
    }

    public function testAnArtistTheFilterDoesNotOfferIsDropped(): void
    {
        $client = self::createClient();
        // Ondřej has no puzzle; the second has only a secret one
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ]);

        foreach ([ArtistFixture::ARTIST_ONDREJ, '018d0080-0000-0000-0000-0000000000ff', 'nonsense'] as $artistId) {
            $component = $this->createLiveComponent('PuzzleSearch', ['artistId' => $artistId], $client);
            $component->setRouteLocale('en');
            $crawler = new Crawler($component->refresh()->render()->toString());

            $puzzleSearch = $component->component();
            self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);
            self::assertNull($puzzleSearch->artistId, $artistId);
            self::assertCount(0, $crawler->filter('#puzzle-search-artist option[selected]'), $artistId);
            self::assertStringNotContainsString(ArtistFixture::ARTIST_ONDREJ_NAME, $crawler->html());
        }
    }

    public function testTheLoadMoreEndpointAndTheOptionsEndpoint(): void
    {
        $client = self::createClient();
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA]);

        $client->request('GET', '/en/puzzle-search-items', ['artist' => ArtistFixture::ARTIST_CLARA, 'offset' => 0]);
        self::assertResponseIsSuccessful();
        /** @var array{html: string, hasMore: bool} $page */
        $page = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([PuzzleFixture::PUZZLE_4000], $this->listedPuzzleIds(new Crawler($page['html'])));
        self::assertFalse($page['hasMore']);

        // Guests too, only artists with a puzzle that is not secret, the count without the secret one
        $client->request('GET', '/-/artists/filter-options', ['q' => '']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('public', (string) $client->getResponse()->headers->get('Cache-Control'));
        /** @var array{artists: list<array{value: string, text: string, name: string, count: int}>} $options */
        $options = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            ['value' => ArtistFixture::ARTIST_CLARA, 'text' => ArtistFixture::ARTIST_CLARA_NAME . ' (1)', 'name' => ArtistFixture::ARTIST_CLARA_NAME, 'count' => 1],
            ['value' => ArtistFixture::ARTIST_MILO, 'text' => ArtistFixture::ARTIST_MILO_NAME . ' (1)', 'name' => ArtistFixture::ARTIST_MILO_NAME, 'count' => 1],
        ], $options['artists']);
    }

    public function testThePuzzleListsCarryTheArtistsForTheirFilter(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        // PLAYER_REGULAR's wishlist holds PUZZLE_4000
        $crawler = $client->request('GET', '/en/wish-list/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();

        $item = $crawler->filter('[data-collection-filter-target="item"][data-puzzle-id="' . PuzzleFixture::PUZZLE_4000 . '"]');
        self::assertCount(1, $item);
        self::assertSame(
            [['id' => ArtistFixture::ARTIST_CLARA, 'name' => ArtistFixture::ARTIST_CLARA_NAME], ['id' => ArtistFixture::ARTIST_MILO, 'name' => ArtistFixture::ARTIST_MILO_NAME]],
            json_decode((string) $item->attr('data-artists'), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertStringEndsWith("clara brushwood\nmilo inkwell\n", (string) $item->attr('data-search'));

        // A puzzle without artists says so (an item without the attribute is one a stream re-rendered)
        $others = $crawler->filter('[data-collection-filter-target="item"]:not([data-puzzle-id="' . PuzzleFixture::PUZZLE_4000 . '"])');
        self::assertGreaterThan(0, $others->count());
        self::assertSame('[]', $others->first()->attr('data-artists'));

        // Offered while a puzzle names an artist, not at all without one
        self::assertCount(1, $crawler->filter('.filter-bar > [data-filter-pill="artist"]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-filter-part="artist"]:not([hidden]) select[data-collection-filter-target="artist"]'));

        self::linkArtists(PuzzleFixture::PUZZLE_4000, []);
        $crawler = $client->request('GET', '/en/wish-list/' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter('[data-filter-pill="artist"], [data-filter-part="artist"]'));
    }

    public function testTheMarketplaceFiltersByArtist(): void
    {
        $client = self::createClient();
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO]);

        $component = $this->createLiveComponent('MarketplaceListing', ['artist' => strtoupper(ArtistFixture::ARTIST_MILO)], $client);
        $component->setRouteLocale('en');
        $crawler = new Crawler($component->render()->toString());

        $marketplace = $component->component();
        self::assertInstanceOf(MarketplaceListing::class, $marketplace);
        self::assertSame(ArtistFixture::ARTIST_MILO, $marketplace->artist);
        self::assertNotSame([], $marketplace->getItems());
        foreach ($marketplace->getItems() as $item) {
            self::assertSame(PuzzleFixture::PUZZLE_500_01, $item->puzzleId);
        }

        self::assertSame(ArtistFixture::ARTIST_MILO, $crawler->filter('#marketplace-artist option[selected]')->attr('value'));
        self::assertStringContainsString('artist=' . ArtistFixture::ARTIST_MILO, $marketplace->getReturnUrl());

        // An artist no listing names is no filter (the select could not show it)
        $component = $this->createLiveComponent('MarketplaceListing', ['artist' => ArtistFixture::ARTIST_ONDREJ], $client);
        $component->setRouteLocale('en');
        $component->render();
        $marketplace = $component->component();
        self::assertInstanceOf(MarketplaceListing::class, $marketplace);
        self::assertSame('', $marketplace->artist);
    }

    public function testTheProfileResultsFilterAndSearchByArtist(): void
    {
        $client = self::createClient();
        // PLAYER_REGULAR solved PUZZLE_500_01 and PUZZLE_1000_02 solo
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO]);
        self::linkArtists(PuzzleFixture::PUZZLE_1000_02, [ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO]);

        $results = $this->solvedPuzzles($client, ['artist' => ArtistFixture::ARTIST_CLARA]);
        self::assertSame([PuzzleFixture::PUZZLE_1000_02], $this->soloPuzzleIds($results));
        self::assertSame(1, $results->getActiveFiltersCount());

        $artists = $results->getAvailableArtists();
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, ArtistFixture::ARTIST_CLARA_NAME], array_column($artists, 'name'));
        self::assertSame(2, $artists[0]['count'], 'Distinct puzzles, not results');

        $results = $this->solvedPuzzles($client, ['searchQuery' => 'INKWÉLL']);
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_02], $this->soloPuzzleIds($results));

        // Not an artist id = no filter
        $results = $this->solvedPuzzles($client, ['artist' => 'nonsense']);
        self::assertSame('', $results->artist);
        self::assertSame(0, $results->getActiveFiltersCount());
    }

    public function testTheHeaderSearchShowsArtistsAndFindsTheirPuzzles(): void
    {
        $client = self::createClient();
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ]);

        $component = $this->createLiveComponent('GlobalSearch', ['query' => 'inkwell'], $client);
        $component->setRouteLocale('en');
        $crawler = new Crawler($component->render()->toString());

        $artistLinks = $crawler->filter('.global-search-artist a');
        self::assertCount(1, $artistLinks);
        self::assertSame('/en/puzzle/artist/milo-inkwell', $artistLinks->attr('href'));
        self::assertStringContainsString('(1)', $artistLinks->text());
        self::assertCount(1, $crawler->filter('.global-search-results .puzzle-name a[href$="/' . PuzzleFixture::PUZZLE_4000 . '"]'));

        // An artist only a secret puzzle has: no group, and its puzzle is not found by the name
        $component = $this->createLiveComponent('GlobalSearch', ['query' => 'paletka'], $client);
        $component->setRouteLocale('en');
        $crawler = new Crawler($component->render()->toString());
        self::assertCount(0, $crawler->filter('.global-search-artist'));
        self::assertCount(0, $crawler->filter('.global-search-results .puzzle-name a'));
    }

    /**
     * The site search (docs/features/site-search.md): the artists group and the puzzle found by its artist's name, a
     * secret puzzle's artist nowhere
     */
    public function testTheSiteSearchShowsArtistsAndFindsTheirPuzzles(): void
    {
        $client = self::createClient();
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ]);

        $crawler = $client->request('GET', '/en/search/results?q=inkwell');
        self::assertResponseIsSuccessful();
        $artistLinks = $crawler->filter('[data-site-search-group="artists"] a');
        self::assertCount(1, $artistLinks);
        self::assertSame('/en/puzzle/artist/milo-inkwell', $artistLinks->attr('href'));
        self::assertCount(1, $crawler->filter('[data-site-search-group="puzzles"] a[href$="/' . PuzzleFixture::PUZZLE_4000 . '"]'));

        $crawler = $client->request('GET', '/en/search/results?q=paletka');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-site-search-group="artists"]'));
        self::assertCount(0, $crawler->filter('[data-site-search-group="puzzles"]'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function solvedPuzzles(KernelBrowser $client, array $data): PlayerSolvedPuzzles
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $client);
        $component->setRouteLocale('en');

        foreach ($data as $prop => $value) {
            $component->set($prop, $value);
        }

        $results = $component->component();
        self::assertInstanceOf(PlayerSolvedPuzzles::class, $results);
        $results->populate();

        return $results;
    }

    /**
     * @return list<string>
     */
    private function soloPuzzleIds(PlayerSolvedPuzzles $results): array
    {
        $ids = [];

        foreach ($results->soloSolvedPuzzles as $group) {
            foreach ($group as $solvedPuzzle) {
                $ids[] = $solvedPuzzle->puzzleId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    private function listedPuzzleIds(Crawler $crawler): array
    {
        return array_map(
            static fn (string $id): string => substr($id, strlen('puzzle-list-item-')),
            $crawler->filter('[id^="puzzle-list-item-"]')->each(static fn (Crawler $item): string => (string) $item->attr('id')),
        );
    }
}
