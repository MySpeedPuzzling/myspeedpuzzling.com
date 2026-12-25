<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The public artist pages (docs/features/artists/README.md "P4"): the A-Z list, an artist's page (noindex below
 * ArtistPageStats::MIN_INDEXABLE_PUZZLES, 301 from an old slug and from /page/1), "For artists" and the puzzle page's
 * linked artist line with its JSON-LD `creator`.
 */
final class ArtistPagesControllerTest extends WebTestCase
{
    public function testTheListNamesArtistsWithAPuzzle(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/artists');

        $this->assertResponseIsSuccessful();
        self::assertSame('index, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame(
            ['/en/puzzle/artist/clara-brushwood', '/en/puzzle/artist/milo-inkwell'],
            $crawler->filter('[data-artist-entry] a')->extract(['href']),
        );
        // Ondřej Paletka has no puzzle
        self::assertStringNotContainsString(ArtistFixture::ARTIST_ONDREJ_NAME, (string) $browser->getResponse()->getContent());
        self::assertSame(['About artist pages'], $crawler->filter('main a[href="/en/for-artists"]')->each(static fn ($link): string => $link->text()), 'not the whole sentence');
        $this->assertJsonLdIsValid($crawler);
    }

    /**
     * Like the organizations directory: a list that lists nobody is noindex and not in the sitemap (production had no
     * artist yet the day the pages shipped)
     */
    public function testAnEmptyListIsNotIndexedNorInTheSitemap(): void
    {
        $browser = self::createClient();
        // PUZZLE_4000 carries the only artists - kept secret, nobody is listed
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_until = '2099-12-31' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_4000],
        );

        $crawler = $browser->request('GET', '/en/puzzle/artists');
        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(0, $crawler->filter('[data-artist-entry]'));

        $browser->request('GET', '/sitemap-artists.xml');
        $this->assertResponseIsSuccessful();
        $sitemap = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<urlset', $sitemap);
        self::assertStringNotContainsString('/en/puzzle/artists', $sitemap);
        self::assertStringNotContainsString('/puzzle/autori', $sitemap);
    }

    public function testASearchNarrowsTheListAndIsNotIndexed(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/artists?q=brush');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        // The whole list stays for the realtime search to widen again - what does not match is hidden
        self::assertSame(['/en/puzzle/artist/clara-brushwood'], $crawler->filter('[data-artist-entry]:not([hidden]) a')->extract(['href']));
        self::assertCount(2, $crawler->filter('[data-artist-entry]'));

        $crawler = $browser->request('GET', '/en/puzzle/artists?q=%3Cscript%3E');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-artist-entry]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-directory-search-no-match]:not([hidden])'));
        self::assertStringNotContainsString('<script>', $crawler->filter('[data-directory-search-no-match]')->html());
    }

    public function testAThinArtistPageIsNotIndexed(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/artist/clara-brushwood');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, $crawler->filter('h1')->text());
        self::assertCount(1, $crawler->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_4000));
        // No photo yet: the initial
        self::assertSame('C', $crawler->filter('[data-artist-initial]')->text());
        self::assertSame(['About artist pages'], $crawler->filter('main a[href="/en/for-artists"]')->each(static fn ($link): string => $link->text()), 'not the whole sentence');
        $this->assertJsonLdIsValid($crawler);
    }

    public function testAnArtistWithEnoughPuzzlesIsIndexedAndFilteredByPieces(): void
    {
        $browser = self::createClient();
        $this->link([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], ArtistFixture::ARTIST_CLARA);

        $crawler = $browser->request('GET', '/en/puzzle/artist/clara-brushwood');

        $this->assertResponseIsSuccessful();
        self::assertSame('index, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame('http://localhost/en/puzzle/artist/clara-brushwood', $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(3, $crawler->filter('[id^="puzzle-list-item-"]'));
        self::assertSame(
            ['/en/puzzle/artist/clara-brushwood', '/en/puzzle/artist/clara-brushwood?pieces=500', '/en/puzzle/artist/clara-brushwood?pieces=2000-'],
            $crawler->filter('[data-artist-pieces] a')->extract(['href']),
        );

        // A filtered view is not indexed and keeps its filter
        $crawler = $browser->request('GET', '/en/puzzle/artist/clara-brushwood?pieces=500');
        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(2, $crawler->filter('[id^="puzzle-list-item-"]'));
        self::assertSame('/en/puzzle/artist/clara-brushwood?pieces=500', $crawler->filter('[data-artist-pieces] a[aria-current]')->attr('href'));

        // A piece count without a puzzle: one way back
        $nothing = $browser->request('GET', '/en/puzzle/artist/clara-brushwood?pieces=1500')->filter('[data-testid="nothing-found"]');
        self::assertSame('No puzzle fits this filter Clear all', $nothing->filter('.nothing-here-words')->text());
        self::assertSame(['/en/puzzle/artist/clara-brushwood'], $nothing->filter('a')->extract(['href']));

        // Anything but a chip is the whole list
        $crawler = $browser->request('GET', '/en/puzzle/artist/clara-brushwood?pieces=1-99999');
        self::assertCount(3, $crawler->filter('[id^="puzzle-list-item-"]'));
    }

    public function testAnArtistWithoutPuzzlesIsReachableButNotIndexed(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/puzzle/autor/ondrej-paletka');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame('Zatím žádné puzzle v naší databázi neuvádí tohoto autora', $crawler->filter('[data-testid="artist-no-puzzles"] .nothing-here-words')->text());
    }

    public function testPagesAndSlugsRedirect(): void
    {
        $browser = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $clara = $entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA);
        self::assertNotNull($clara);
        $entityManager->persist(new ArtistSlugRedirect('clara-old-name', $clara, TestClock::now()));
        $entityManager->flush();

        $browser->request('GET', '/en/puzzle/artist/clara-brushwood/page/1?pieces=500');
        $this->assertResponseRedirects('/en/puzzle/artist/clara-brushwood?pieces=500', 301);

        $browser->request('GET', '/de/puzzle/kuenstler/clara-old-name?pieces=500');
        $this->assertResponseRedirects('/de/puzzle/kuenstler/clara-brushwood?pieces=500', 301);

        $browser->request('GET', '/en/puzzle/artist/clara-old-name/page/2');
        $this->assertResponseRedirects('/en/puzzle/artist/clara-brushwood/page/2', 301);

        $browser->request('GET', '/en/puzzle/artist/nobody-of-that-name');
        $this->assertResponseStatusCodeSame(404);

        // Clara has one puzzle - there is no page 2
        $browser->request('GET', '/en/puzzle/artist/clara-brushwood/page/2');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testTheProfileIsShownSafely(): void
    {
        $browser = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $clara = $entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA);
        self::assertNotNull($clara);
        $clara->bio = "Paints <script>alert(1)</script> gardens.\nSecond line";
        $clara->countryCode = 'cz';
        $clara->links = ['https://clara.example.com', 'javascript:alert(1)', 'https://instagram.com/clara'];
        $clara->photo = 'artists/clara.jpg';
        $entityManager->flush();

        $crawler = $browser->request('GET', '/en/puzzle/artist/clara-brushwood');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)', $content);
        self::assertStringNotContainsString('javascript:', $content);
        self::assertStringContainsString('Paints &lt;script&gt;alert(1)&lt;/script&gt; gardens.<br>', $crawler->filter('[data-artist-bio]')->html());
        self::assertSame(['https://clara.example.com', 'https://instagram.com/clara'], $crawler->filter('[data-artist-links] a')->extract(['href']));
        self::assertSame(['nofollow ugc noopener noreferrer', 'nofollow ugc noopener noreferrer'], $crawler->filter('[data-artist-links] a')->extract(['rel']));
        self::assertStringContainsString('Czechia', $crawler->filter('[data-artist-country]')->text());
        // The photo instead of the initial, also the page's preview picture
        self::assertCount(0, $crawler->filter('[data-artist-initial]'));
        self::assertStringEndsWith('/preset:avatar/plain/artists/clara.jpg', (string) $crawler->filter('[data-artist-photo]')->attr('src'));
        self::assertStringEndsWith('/preset:puzzle_large/plain/artists/clara.jpg', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));
        // The bio describes the page
        self::assertStringStartsWith('Paints <script>alert(1)</script> gardens. Second line', (string) $crawler->filter('meta[name="description"]')->attr('content'));

        $people = [];

        foreach ($this->assertJsonLdIsValid($crawler) as $block) {
            if (($block['@type'] ?? null) === 'CollectionPage') {
                $people[] = $block['about'];
            }
        }

        self::assertCount(1, $people);
        self::assertIsArray($people[0]);
        self::assertSame('Person', $people[0]['@type']);
        self::assertSame('http://localhost/en/puzzle/artist/clara-brushwood', $people[0]['url']);
        self::assertIsString($people[0]['image']);
        self::assertStringEndsWith('/preset:avatar/plain/artists/clara.jpg', $people[0]['image']);
    }

    public function testForArtistsPageInEveryLanguage(): void
    {
        $browser = self::createClient();

        $urlGenerator = self::getContainer()->get(UrlGeneratorInterface::class);

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $browser->request('GET', $urlGenerator->generate('for_artists', ['_locale' => $locale]));
            $this->assertResponseIsSuccessful($locale);
            self::assertCount(1, $crawler->filter('h1'), $locale);
            self::assertStringNotContainsString('artists.', $crawler->filter('main')->text(), $locale);
            self::assertSame($urlGenerator->generate('artists', ['_locale' => $locale]), $crawler->filter('main a.btn-primary')->first()->attr('href'), $locale);
        }
    }

    public function testThePuzzlePageLinksItsArtists(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // A picture, so the page has its ItemPage block
        $this->givePicture(PuzzleFixture::PUZZLE_4000);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_4000);

        $this->assertResponseIsSuccessful();
        $line = $crawler->filter('.puzzle-head-artists');
        self::assertSame('Artists: Clara Brushwood, Milo Inkwell', $line->text());
        self::assertSame(['/en/puzzle/artist/clara-brushwood', '/en/puzzle/artist/milo-inkwell'], $line->filter('a')->extract(['href']));

        $creators = 0;

        foreach ($this->assertJsonLdIsValid($crawler) as $block) {
            if (in_array($block['@type'] ?? null, ['ItemPage', 'Product'], true)) {
                self::assertSame([
                    ['@type' => 'Person', 'name' => ArtistFixture::ARTIST_CLARA_NAME, 'url' => 'http://localhost/en/puzzle/artist/clara-brushwood'],
                    ['@type' => 'Person', 'name' => ArtistFixture::ARTIST_MILO_NAME, 'url' => 'http://localhost/en/puzzle/artist/milo-inkwell'],
                ], $block['creator'] ?? null);
                $creators++;
            }
        }

        self::assertGreaterThanOrEqual(1, $creators);
    }

    public function testAPuzzleWithOneArtistNamesIt(): void
    {
        $browser = self::createClient();
        $this->link([PuzzleFixture::PUZZLE_500_01], ArtistFixture::ARTIST_MILO);
        $this->givePicture(PuzzleFixture::PUZZLE_500_01);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertSame('Artist: Milo Inkwell', $crawler->filter('.puzzle-head-artists')->text());

        $creators = 0;

        foreach ($this->assertJsonLdIsValid($crawler) as $block) {
            if (in_array($block['@type'] ?? null, ['ItemPage', 'Product'], true)) {
                self::assertSame([['@type' => 'Person', 'name' => ArtistFixture::ARTIST_MILO_NAME, 'url' => 'http://localhost/en/puzzle/artist/milo-inkwell']], $block['creator'] ?? null);
                $creators++;
            }
        }

        self::assertGreaterThanOrEqual(1, $creators);
    }

    public function testAPuzzleWithoutArtistsHasNoCreator(): void
    {
        $browser = self::createClient();
        $this->givePicture(PuzzleFixture::PUZZLE_500_02);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-head-artists'));

        foreach ($this->assertJsonLdIsValid($crawler) as $block) {
            self::assertArrayNotHasKey('creator', $block);
        }
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function link(array $puzzleIds, string $artistId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $artist = $entityManager->find(Artist::class, $artistId);
        self::assertNotNull($artist);

        foreach ($puzzleIds as $puzzleId) {
            $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
            self::assertNotNull($puzzle);
            $puzzle->changeArtists([...$puzzle->artists(), $artist]);
        }

        $entityManager->flush();
    }

    private function givePicture(string $puzzleId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET image = 'artist-test.jpg', image_ratio = 1.0 WHERE id = :id",
            ['id' => $puzzleId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assertJsonLdIsValid(Crawler $crawler): array
    {
        $blocks = [];

        foreach ($crawler->filter('script[type="application/ld+json"]') as $script) {
            $decoded = json_decode((string) $script->textContent, true);
            self::assertIsArray($decoded, 'Invalid JSON-LD: ' . $script->textContent);
            /** @var array<string, mixed> $decoded */
            $blocks[] = $decoded;
        }

        self::assertNotEmpty($blocks);

        return $blocks;
    }
}
