<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SitemapControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessSitemapIndex(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/sitemap.xml');

        $this->assertResponseIsSuccessful();

        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('<sitemapindex', $content);
        self::assertStringContainsString('/sitemap-static.xml', $content);
        self::assertStringContainsString('/sitemap-puzzles-1.xml', $content);
        self::assertStringContainsString('/sitemap-marketplace.xml', $content);
        self::assertStringContainsString('/sitemap-events.xml', $content);
        self::assertStringContainsString('/sitemap-players-1.xml', $content);
        self::assertStringContainsString('/sitemap-feature-requests.xml', $content);
        self::assertStringContainsString('/sitemap-countries.xml', $content);
        self::assertStringContainsString('/sitemap-artists.xml', $content);
    }

    public function testLoggedInUserCanAccessSitemapIndex(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/sitemap.xml');

        $this->assertResponseIsSuccessful();
    }

    public function testSitemapIsCacheableBySharedCaches(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/sitemap.xml');

        $this->assertResponseIsSuccessful();

        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');

        self::assertStringContainsString('public', $cacheControl);
        self::assertStringContainsString('s-maxage=21600', $cacheControl);
        self::assertStringNotContainsString('private', $cacheControl);
    }

    public function testChildSitemapsAreAccessible(): void
    {
        $browser = self::createClient();

        $paths = [
            '/sitemap-static.xml',
            '/sitemap-puzzles-1.xml',
            '/sitemap-marketplace.xml',
            '/sitemap-events.xml',
            '/sitemap-players-1.xml',
            '/sitemap-feature-requests.xml',
            '/sitemap-countries.xml',
        ];

        foreach ($paths as $path) {
            $browser->request('GET', $path);

            $this->assertResponseIsSuccessful(sprintf('Sitemap "%s" should be accessible', $path));

            $content = (string) $browser->getResponse()->getContent();

            self::assertStringContainsString('<urlset', $content, sprintf('Sitemap "%s" should contain a urlset', $path));
            self::assertStringNotContainsString('xhtml:link', $content, sprintf('Sitemap "%s" must not contain hreflang alternates', $path));
        }
    }

    public function testStaticSitemapContainsEveryLocale(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/sitemap-static.xml');

        $this->assertResponseIsSuccessful();

        $content = (string) $browser->getResponse()->getContent();

        foreach (['/en/', '/es/', '/ja/', '/fr/', '/de/'] as $localePrefix) {
            self::assertStringContainsString($localePrefix, $content);
        }
    }

    public function testOutOfRangePuzzlesPageReturnsNotFound(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/sitemap-puzzles-999.xml');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testEventsSitemapListsRoundResultPagesThatHaveResults(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/sitemap-events.xml');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        // Both WJPC 2024 rounds have linked fixture results, the Czech final has none
        self::assertStringContainsString('/en/events/wjpc-2024/results/qualification-round</loc>', $content);
        self::assertStringContainsString('/en/events/wjpc-2024/results/final-round</loc>', $content);
        self::assertStringNotContainsString('/en/events/czech-nationals-2024/results/', $content);
    }

    public function testEventsSitemapListsRoundPagesWithPublishedOfficialResults(): void
    {
        $browser = self::createClient();
        // Results Cup's Final is published, but nobody in it has a ranked result yet
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round SET results_published_at = " . TestClock::SQL_NOW . " WHERE slug = 'final' AND competition_id = :id",
            ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );

        $browser->request('GET', '/sitemap-events.xml');

        $content = (string) $browser->getResponse()->getContent();
        // Group A is published, Group B is not - neither has a time puzzlers added
        self::assertStringContainsString('/en/events/results-cup/results/group-a</loc>', $content);
        self::assertStringNotContainsString('/en/events/results-cup/results/group-b</loc>', $content);
        self::assertStringNotContainsString('/en/events/results-cup/results/final</loc>', $content);
    }
}
