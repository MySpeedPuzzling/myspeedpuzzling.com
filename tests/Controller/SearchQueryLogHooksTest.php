<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\Controller\SiteSearch\SiteSearchControllerTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * docs/features/search-query-log.md: which searches are logged (a text typed into the site search or the puzzle search)
 * and which never are (nothing typed, a search for people, a sort or filter change, "load more"). The write runs after
 * the response - the test client terminates the kernel, so it has happened when the request returns.
 */
final class SearchQueryLogHooksTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testTheSiteSearchLogsTheTypedTextWithoutWhoTypedIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/cs/search/results?q=' . rawurlencode('  zebra puzzle  '));
        self::assertResponseIsSuccessful();

        $rows = $this->rows($browser, 'zebra puzzle');
        self::assertCount(1, $rows);
        self::assertSame('site_search', $rows[0]['surface']);
        self::assertSame('cs', $rows[0]['locale']);
        self::assertTrue($rows[0]['signed_in']);
        self::assertSame('web', $rows[0]['platform']);
        self::assertIsInt($rows[0]['result_count']);
    }

    public function testTheSearchPageAndTheAppsAreLoggedToo(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/search?q=lighthouse');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->rows($browser, 'lighthouse'));

        // The apps' native search screen: its field asks the results endpoint, its page may start with ?q=
        $browser->request('GET', '/en/search/results?q=meadow', server: ['HTTP_USER_AGENT' => SiteSearchControllerTest::NEW_APPS['iOS']]);
        $browser->request('GET', '/native/en/search?q=meadow', server: ['HTTP_USER_AGENT' => SiteSearchControllerTest::NEW_APPS['Android']]);
        self::assertResponseIsSuccessful();

        $rows = $this->rows($browser, 'meadow');
        self::assertSame(['ios', 'android'], array_column($rows, 'platform'));
        self::assertSame([false, false], array_column($rows, 'signed_in'));
    }

    public function testNothingTypedOrASearchForPeopleIsNotLogged(): void
    {
        $browser = self::createClient();
        $before = $this->rowCount($browser);

        $browser->request('GET', '/en/search/results?q=' . rawurlencode('   '));
        $browser->request('GET', '/en/search/results?q=' . rawurlencode('#ABC123'));
        $browser->request('GET', '/en/search/results?q=puzzler&type=players');
        $browser->request('GET', '/en/puzzle-search-items?search=lighthouse&offset=20');

        self::assertSame($before, $this->rowCount($browser));
    }

    public function testThePuzzleSearchLogsAChangedTextOnly(): void
    {
        $browser = self::createClient();
        $component = $this->createLiveComponent('PuzzleSearch', [], $browser);
        $component->setRouteLocale('de');
        $before = $this->rowCount($browser);

        // A filter without a text
        $component->set('pieces', '500');
        self::assertSame($before, $this->rowCount($browser));

        $component->set('search', 'castle');
        $rows = $this->rows($browser, 'castle');
        self::assertCount(1, $rows);
        self::assertSame('puzzle_search', $rows[0]['surface']);
        self::assertSame('de', $rows[0]['locale']);
        self::assertFalse($rows[0]['signed_in']);
        self::assertIsInt($rows[0]['result_count']);

        // A sort or filter change keeps the text: no second row
        $component->call('changeSortBy', ['sort' => 'most-solved']);
        $component->set('pieces', '1000');
        self::assertCount(1, $this->rows($browser, 'castle'));

        // Only spaces: no search
        $component->set('search', '   ');
        self::assertSame($before + 1, $this->rowCount($browser));
    }

    /**
     * A deep link's `?search=` (the site search's "Show all N puzzles" - logged there already) is not typed here
     */
    public function testThePuzzleSearchDoesNotLogADeepLinksText(): void
    {
        $browser = self::createClient();
        $component = $this->createLiveComponent('PuzzleSearch', ['search' => 'harbour'], $browser);
        $component->setRouteLocale('en');

        $component->render();
        $component->refresh();

        self::assertCount(0, $this->rows($browser, 'harbour'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(KernelBrowser $browser, string $query): array
    {
        return $browser->getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT * FROM search_query_log WHERE query = :query ORDER BY id',
            ['query' => $query],
        );
    }

    private function rowCount(KernelBrowser $browser): int
    {
        $count = $browser->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM search_query_log');
        self::assertIsInt($count);

        return $count;
    }
}
