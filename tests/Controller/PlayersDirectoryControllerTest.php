<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Browse all puzzlers". Public fixture players: John Doe + Admin User (cz), Michael Johnson (de), Sarah Williams (gb),
 * Dana Twin + Tom Twin (no country). Jane Smith (us) is private; PLAYER_REGULAR blocks her.
 */
final class PlayersDirectoryControllerTest extends WebTestCase
{
    public function testTheBareWorldPageIsIndexable(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/puzzlers/all');

        self::assertResponseIsSuccessful();
        self::assertSame('index, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSelectorTextContains('h1', 'All puzzlers');
        self::assertSelectorExists('body[data-controller~="players-card"] .players-page');

        $names = $this->names($crawler);
        self::assertContains('John Doe', $names);
        self::assertContains('Sarah Williams', $names);
        self::assertContains('Dana Twin', $names);
        self::assertNotContains('Jane Smith', $names);
        self::assertSelectorTextSame('[data-testid="players-count"]', '12 puzzlers');
    }

    public function testAnyQueryStringIsANoindexVariant(): void
    {
        $browser = self::createClient();

        foreach (['/en/puzzlers/all?scope=cz', '/en/puzzlers/all?sort=name', '/en/puzzlers/all?active=1', '/en/puzzlers/all?limit=48', '/en/puzzlers/all?scope='] as $path) {
            $crawler = $browser->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'), $path);
        }
    }

    public function testACountryScope(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers/all?scope=cz');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'All puzzlers: Czechia');
        self::assertEqualsCanonicalizing(['John Doe', 'Admin User'], $this->names($crawler));
        self::assertSame('cz', $crawler->filter('#players-directory-scope option[selected]')->attr('value'));
        self::assertSelectorExists('.players-directory-back a[href="/en/puzzlers?scope=cz"]');
    }

    public function testFiltersAndSortComeFromTheUrl(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/puzzlers/all?swaps=1&sort=name');

        self::assertResponseIsSuccessful();
        // Sell/swap lists: Admin User and Sarah Williams
        self::assertSame(['Admin User', 'Sarah Williams'], $this->names($crawler));
        self::assertSelectorExists('input[name="swaps"][checked]');
        self::assertSelectorNotExists('input[name="active"][checked]');
        self::assertSame(['Swaps puzzles'], $crawler->filter('.filter-bar [aria-current="true"]')->each(static fn (Crawler $pill): string => trim($pill->text())));
        self::assertSame('A–Z', $crawler->filter('.filter-sort [aria-current="page"]')->text());
        // Every pill keeps the order, a second tap switches its own filter off
        self::assertSame('/en/puzzlers/all?sort=name#players-directory', $crawler->filter('#filter-swaps')->attr('href'));
        self::assertSame('/en/puzzlers/all?swaps=1&sort=name&active=1#players-directory', $crawler->filter('#filter-active')->attr('href'));
        self::assertSelectorTextContains('.players-directory-card-chips', 'Swaps');
    }

    /**
     * docs/features/mobile-apps/native-chrome.md "One screen for one list": pushed, every tap stacked another screen
     */
    public function testInTheAppsTheListReplacesItsOwnScreen(): void
    {
        $browser = self::createClient();
        $inserted = self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player (id, user_id, code, name, registered_at) SELECT gen_uuid_v7(), 'auth0|directory-' || n, 'dirapp' || n, 'Directory ' || n, "
            . TestClock::SQL_NOW . ' FROM generate_series(1, 20) n',
        );
        self::assertSame(20, $inserted);

        foreach (['Mozilla/5.0 (iPhone) Hotwire Native iOS; Turbo Native iOS;' => true, 'Mozilla/5.0 (Macintosh) Safari/605.1.15' => false] as $userAgent => $app) {
            $crawler = $browser->request('GET', '/en/puzzlers/all', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();

            $links = $crawler->filter('.players-directory .show-more a, .community-full-list-controls a');
            // Show more (the rest at once, so no "Show all"), the four periods, All / Solo
            self::assertCount(7, $links, $userAgent);

            // "Show more" fills its own frame and writes the longer list's address over this one everywhere
            self::assertSame([...array_fill(0, 6, $app ? 'replace' : ''), 'replace'], $links->extract(['data-turbo-action']), $userAgent);
            self::assertSame('players-directory-cards', $links->last()->attr('data-turbo-frame'), $userAgent);
            self::assertCount(1, $crawler->filter('turbo-frame#players-directory-cards[target="_top"] .show-more'), $userAgent);

            $filters = $browser->request('GET', '/en/puzzlers/all?scope=cz&swaps=1', server: ['HTTP_USER_AGENT' => $userAgent])->filter('.filter-place a, .filter-place form');
            self::assertGreaterThan(10, count($filters));
            self::assertSame(array_fill(0, count($filters), $app ? 'replace' : ''), $filters->extract(['data-turbo-action']), $userAgent);
        }
    }

    public function testNobodyMatchingOffersToClearTheFilters(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/puzzlers/all?scope=cz&instagram=1&sort=recent');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->names($crawler));
        // No country chosen: a filter's words, not the Players page's place "World"
        self::assertSame('All countries', $crawler->filter('#players-directory-scope option[value=""]')->text());
        self::assertSelectorTextSame('.nothing-here-title', 'Nobody fits both filters');
        self::assertSame(
            '/en/puzzlers/all?sort=recent#players-directory',
            $crawler->filter('.nothing-here a')->attr('href'),
        );
        self::assertSame('Clear all', $crawler->filter('.nothing-here a')->text());
        self::assertSelectorNotExists('.filter-row .filter-clear', 'never two in view');

        $browser->request('GET', '/en/puzzlers/all?scope=cz&instagram=1&swaps=1&events=1');
        self::assertSelectorTextSame('.nothing-here-title', 'Nobody fits all 4 filters');
    }

    public function testCardsOpenThePlayerCardAndLinkTheProfile(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/puzzlers/all?scope=gb');

        $card = $crawler->filter('.players-directory-card');
        self::assertCount(1, $card);
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $card->attr('href'));
        self::assertSame('/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_STRIPE, $card->attr('data-player-card'));
        // Every player fits on one page - no "Show more"
        self::assertSelectorNotExists('.players-directory-more');
    }

    public function testTheViewersBlocksApply(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET is_private = false WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_PRIVATE],
        );

        $crawler = $browser->request('GET', '/en/puzzlers/all');
        self::assertContains('Jane Smith', $this->names($crawler));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzlers/all');

        self::assertResponseIsSuccessful();
        self::assertNotContains('Jane Smith', $this->names($crawler));
        self::assertContains('John Doe', $this->names($crawler));
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('.players-directory-card-name')->each(
            static fn (Crawler $name): string => trim($name->text()),
        );
    }
}
