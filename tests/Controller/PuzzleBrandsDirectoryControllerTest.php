<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\CatalogueTestData;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PuzzleBrandsDirectoryControllerTest extends WebTestCase
{
    use CatalogueTestData;

    public function testListsAndLinksTheIndexableBrandHubs(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        $crawler = $browser->request('GET', '/en/puzzle/brands');

        $this->assertResponseIsSuccessful();
        self::assertJsonLdIsValid($crawler);
        self::assertSame('index, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame('Puzzle brands', $crawler->filter('h1')->text());
        self::assertSame('http://localhost/en/puzzle/brands', $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame('http://localhost/puzzle/znacky', $crawler->filter('link[rel="alternate"][hreflang="cs"]')->attr('href'));

        // A–Z sections link every indexable brand hub
        self::assertCount(1, $crawler->filter('#brands-r a[href="/en/puzzle/brand/ravensburger"]'));
        self::assertCount(1, $crawler->filter('#brands-t a[href="/en/puzzle/brand/trefl"]'));
        self::assertStringContainsString('Ravensburger', $crawler->filter('#brands-r')->text());
        self::assertCount(1, $crawler->filter('a[href="#brands-r"]'), 'Letter navigation');

        // "Most popular brands" block at the top
        $popular = $crawler->filter('h2:contains("Most popular brands") + .place-links a[href="/en/puzzle/brand/ravensburger"]');
        self::assertCount(1, $popular);
        self::assertCount(1, $popular->filter('[data-brand-logo]'), 'The logo or the initial stands in front');

        // Unknown Brand is unapproved with a single unsolved puzzle - its hub is noindex
        self::assertStringNotContainsString('unknown-brand', (string) $browser->getResponse()->getContent());
    }

    public function testShowsTheLogoOrTheInitialOfEveryBrand(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE manufacturer SET logo = 'brand-logo/trefl-logo.png' WHERE slug = 'trefl'",
        );
        self::clearCatalogueStatsCache($browser->getContainer());

        $crawler = $browser->request('GET', '/en/puzzle/brands');

        $this->assertResponseIsSuccessful();
        $logo = $crawler->filter('#brands-t [data-brand-entry] img[data-brand-logo]');
        self::assertCount(1, $logo);
        self::assertStringEndsWith('/preset:puzzle_small/plain/brand-logo/trefl-logo.png', (string) $logo->attr('src'));
        self::assertSame('', $logo->attr('alt'));
        // A brand without a logo: its initial in the same square
        self::assertSame('R', $crawler->filter('#brands-r [data-brand-entry] span[data-brand-logo]')->first()->text());
    }

    /**
     * `?q=` (the URL the realtime search keeps, the form without JavaScript): the whole list stays in the page for the
     * browser to widen again, what does not match is hidden - its letter too
     */
    public function testASearchHidesWhatDoesNotMatchAndIsNotIndexed(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        // Case and accents ignored
        $crawler = $browser->request('GET', '/en/puzzle/brands?q=RÁVENS');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame(['/en/puzzle/brand/ravensburger'], $crawler->filter('[data-brand-entry]:not([hidden]) a')->extract(['href']));
        self::assertGreaterThan(1, $crawler->filter('[data-brand-entry]')->count(), 'The others are in the page, hidden');
        self::assertCount(1, $crawler->filter('#brands-t[hidden]'));
        self::assertCount(0, $crawler->filter('#brands-r[hidden]'));
        self::assertCount(1, $crawler->filter('[data-section="brands-t"][hidden]'), 'Its letter link too');
        self::assertCount(2, $crawler->filter('[data-directory-search-target="whileBrowsing"][hidden]'), '"Most popular" and the letters wait');
        self::assertCount(1, $crawler->filter('[data-directory-search-target="showAll"]:not([hidden]) a[href="/en/puzzle/brands"]'));
        self::assertCount(1, $crawler->filter('[data-directory-search-no-match][hidden]'));

        $crawler = $browser->request('GET', '/en/puzzle/brands?q=%3Cscript%3E');
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-brand-entry]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-directory-search-no-match]:not([hidden])'));
        self::assertStringNotContainsString('<script>', $crawler->filter('[data-directory-search-no-match]')->html());
        self::assertSame('Nothing found for “<script>”', $crawler->filter('[data-directory-search-no-match] .nothing-here-title')->text());
        self::assertSame('/en/puzzle/brands', $crawler->filter('[data-directory-search-no-match] a')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-directory-search-target="showAll"][hidden]'), 'One way out');
    }

    public function testIsNotMistakenForAPuzzleId(): void
    {
        $browser = self::createClient();

        foreach (['/en/puzzle/brands', '/puzzle/znacky', '/de/puzzle/marken', '/es/puzzles/marcas', '/fr/puzzle/marques', '/ja/パズル/ブランド'] as $path) {
            $crawler = $browser->request('GET', $path);

            $this->assertResponseIsSuccessful($path);
            self::assertGreaterThan(0, $crawler->filter('section[id^="brands-"]')->count(), $path);
        }
    }

    public function testLinkedFromThePuzzleDatabaseAndTheBrandHub(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle');
        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[href="/en/puzzle/brands"]')->count());

        $crawler = $browser->request('GET', '/en/puzzle/brand/trefl');
        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[href="/en/puzzle/brands"]')->count());
    }
}
