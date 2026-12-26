<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\AddComparisonSubject;
use SpeedPuzzling\Web\Results\ComparisonLineUp;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The comparison launcher (docs/features/player-comparison.md, D2): a pill on every page while a line-up holds somebody
 * other than the viewer - built from the viewer's own profile row, so it and the header's compare state cost no query.
 */
final class ComparisonLauncherTest extends WebTestCase
{
    use QueryCountAssertions;

    public function testThePillShowsTheNewestThreeAndHowManyAndOpensTheNewestLineUp(): void
    {
        // PLAYER_WITH_STRIPE: Solo = self + PLAYER_ADMIN + PLAYER_REGULAR, then the PLAYER_REGULAR & PLAYER_PRIVATE pair
        $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);

        $launcher = $crawler->filter('.comparison-launcher');
        self::assertCount(1, $launcher);
        self::assertStringNotContainsString('is-new', (string) $launcher->attr('class'));
        self::assertStringNotContainsString('is-aside', (string) $launcher->attr('class'));
        // The web keeps room for the system's bar (only the Android app does not - testTheAndroidAppKeepsNoRoomForTheNavigationBar)
        self::assertStringNotContainsString('is-android-app', (string) $launcher->attr('class'));
        $pill = $launcher->filter('a.comparison-launcher-link');
        self::assertCount(1, $pill);
        self::assertSame('/en/compare?kind=pairs', $pill->attr('href'));
        self::assertSame('Open comparison, 3 in your line-up', $pill->attr('aria-label'));
        self::assertSame('Compare', trim($pill->filter('.comparison-launcher-text')->text()));
        self::assertSame('3', trim($pill->filter('.comparison-launcher-count')->text()));

        // The chevron puts it aside, the edge tab brings it back - both named for screen readers
        self::assertSame('Move the Compare button aside', $launcher->filter('button.comparison-launcher-aside')->attr('aria-label'));
        self::assertSame('Show the Compare button, 3 in your line-up', $launcher->filter('button.comparison-launcher-tab')->attr('aria-label'));

        // Newest first: the pair is the icon of a pair, never faces; the players are avatars (never the viewer)
        $faces = $pill->filter('.comparison-launcher-face');
        self::assertCount(3, $faces);
        self::assertCount(1, OwnIconFinder::find($faces->eq(0), 'pair'));
        self::assertCount(1, $faces->eq(1)->filter('.lb-avatar'));
        self::assertCount(1, $faces->eq(2)->filter('.lb-avatar'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $pill->outerHtml());

        // Room for it under the footer's last links
        self::assertStringContainsString('has-comparison-launcher', (string) $crawler->filter('body')->attr('class'));
    }

    public function testNoPillWithoutSomebodyToCompareOrForGuests(): void
    {
        $browser = self::createClient();

        // PLAYER_ADMIN's line-ups are empty
        $crawler = $this->page(PlayerFixture::PLAYER_ADMIN, '/en/hub', $browser);
        self::assertCount(0, $crawler->filter('.comparison-launcher'));
        self::assertStringNotContainsString('has-comparison-launcher', (string) $crawler->filter('body')->attr('class'));

        $crawler = $this->page(null, '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, $browser);
        self::assertCount(0, $crawler->filter('.comparison-launcher'));
    }

    public function testNoPillWhereAnotherBarSitsAtTheBottomOrAClockRuns(): void
    {
        $browser = self::createClient();

        foreach (['/en/multiscan', '/en/stopwatch', '/en/compare', '/en/my-photos/select'] as $url) {
            $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, $url, $browser);
            self::assertCount(0, $crawler->filter('.comparison-launcher'), $url);
            self::assertStringNotContainsString('has-comparison-launcher', (string) $crawler->filter('body')->attr('class'), $url);
        }
    }

    /**
     * The pill must not sit over a form's controls or a chat's composer: those pages opt out with
     * `hide_comparison_launcher` (base.html.twig)
     */
    public function testNoPillOnPagesWhoseMainContentIsAFormOrAChat(): void
    {
        $browser = self::createClient();
        $timeId = $browser->getContainer()->get(Connection::class)->fetchOne(
            "SELECT id FROM puzzle_solving_time WHERE player_id = :playerId AND puzzling_type = 'solo' ORDER BY id LIMIT 1",
            ['playerId' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertIsString($timeId);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE collection SET organization_id = :organization WHERE id = :id',
            ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => CollectionFixture::COLLECTION_STRIPE_TREFL],
        );

        $pages = [
            '/en/puzzle-add',
            '/en/puzzle-add?mode=relax',
            '/en/puzzle-add?mode=collection',
            '/en/edit-time/' . $timeId,
            '/en/edit-profile',
            '/en/settings',
            '/en/settings/features',
            '/en/edit-profile/change-password',
            '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE,
            '/en/feedback',
            '/en/report/player/' . PlayerFixture::PLAYER_REGULAR,
            '/en/feature-requests/new',
            '/en/create-collection',
            '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL . '/organization',
        ];

        foreach ($pages as $url) {
            $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, $url, $browser);
            self::assertCount(0, $crawler->filter('.comparison-launcher'), $url);
            self::assertStringNotContainsString('has-comparison-launcher', (string) $crawler->filter('body')->attr('class'), $url);
        }

        // …while the browsing pages keep it
        foreach (['/en/hub', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, '/en/recent-activity', '/en/pairs-and-teams'] as $url) {
            $crawler = $this->page(PlayerFixture::PLAYER_WITH_STRIPE, $url, $browser);
            self::assertCount(1, $crawler->filter('a.comparison-launcher-link'), $url);
        }
    }

    public function testThePillPopsInOnlyRightAfterSomethingWasAdded(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', '/en/compare/add', [
            '_token' => 'csrf-token',
            'subject' => 'p-' . PlayerFixture::PLAYER_WITH_STRIPE,
            'return' => '/en/hub',
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $crawler = $browser->followRedirect();

        $launcher = $crawler->filter('.comparison-launcher');
        self::assertCount(1, $launcher);
        self::assertStringContainsString('is-new', (string) $launcher->attr('class'));
        $pill = $launcher->filter('a.comparison-launcher-link');
        self::assertSame('/en/compare?kind=solo', $pill->attr('href'));
        self::assertSame('1', trim($pill->filter('.comparison-launcher-count')->text()));

        $crawler = $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString('is-new', (string) $crawler->filter('.comparison-launcher')->attr('class'));
    }

    /**
     * Put aside (comparison_launcher_controller.js sets the cookie): the server renders the edge tab at once - no pill
     * that a script folds away after the page shows - until something is added, when the pill is out in full again
     */
    public function testAPillPutAsideStaysAsideUntilSomethingIsAdded(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->getCookieJar()->set(new Cookie(ComparisonLineUp::LAUNCHER_ASIDE_COOKIE, '1'));

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $launcher = $crawler->filter('.comparison-launcher');
        self::assertCount(1, $launcher);
        self::assertStringContainsString('is-aside', (string) $launcher->attr('class'));
        self::assertSame(ComparisonLineUp::LAUNCHER_ASIDE_COOKIE, $launcher->attr('data-comparison-launcher-cookie-value'));

        $browser->request('POST', '/en/compare/add', [
            '_token' => 'csrf-token',
            'subject' => 'p-' . PlayerFixture::PLAYER_WITH_FAVORITES,
            'return' => '/en/hub',
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $crawler = $browser->followRedirect();
        $launcher = $crawler->filter('.comparison-launcher');
        self::assertStringContainsString('is-new', (string) $launcher->attr('class'));
        self::assertStringNotContainsString('is-aside', (string) $launcher->attr('class'));

        // The next page: aside again, as the player left it
        $crawler = $browser->request('GET', '/en/hub');
        self::assertStringContainsString('is-aside', (string) $crawler->filter('.comparison-launcher')->attr('class'));
    }

    /**
     * The Android app's web view ends above the native tab bar but still reports the system navigation bar as its bottom
     * safe area (SideInsets.kt passes the inset on): the pill and the spacer keep no room for it there (it floated a
     * navigation bar's height above the tab bar - tester report 2026-12-12). iOS and the web keep the inset.
     */
    public function testTheAndroidAppKeepsNoRoomForTheNavigationBar(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.0.0; build/1240; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar nav-badges]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('is-android-app', (string) $crawler->filter('.comparison-launcher')->attr('class'));
        self::assertStringContainsString('is-android-app', (string) $crawler->filter('.comparison-launcher-spacer')->attr('class'));

        $crawler = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.0.0; build/1240; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges]; Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('is-android-app', (string) $crawler->filter('.comparison-launcher')->attr('class'));
        self::assertCount(1, $crawler->filter('.comparison-launcher-spacer'));
    }

    public function testThePillAndTheHeaderStateCostNoQuery(): void
    {
        $browser = self::createClient();
        // PLAYER_WITH_FAVORITES starts with empty line-ups
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $pages = [
            '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE,
            '/en/hub',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
            '/en/teams/' . $this->fixturePairId($browser),
        ];

        $before = [];

        foreach ($pages as $url) {
            $before[$url] = $this->countedPage($browser, $url);
            self::assertCount(0, $browser->getCrawler()->filter('.comparison-launcher'), $url);
        }

        $bus = $browser->getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new AddComparisonSubject(PlayerFixture::PLAYER_WITH_FAVORITES, 'p-' . PlayerFixture::PLAYER_WITH_STRIPE));
        $bus->dispatch(new AddComparisonSubject(PlayerFixture::PLAYER_WITH_FAVORITES, 't-' . $this->fixturePairId($browser)));

        foreach ($pages as $url) {
            self::assertSame($before[$url], $this->countedPage($browser, $url), $url . ': the line-up rides on the viewer\'s profile row');
            self::assertCount(1, $browser->getCrawler()->filter('.comparison-launcher'), $url);

            $lineUpStatements = array_filter(
                $this->executedSql($browser),
                static fn (string $sql): bool => str_contains($sql, 'comparison_subject'),
            );
            self::assertCount(1, $lineUpStatements, $url . ': only the profile row reads the line-up');
        }

        // …and the pair's page knows it is in the line-up
        $crawler = $browser->getCrawler();
        self::assertCount(1, $crawler->filter('a.team-compare[href="/en/compare?kind=pairs"]'));
    }

    private function countedPage(KernelBrowser $browser, string $url): int
    {
        // Once to warm up, once counted
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }

    /**
     * The server sets the cookie again (Safari caps a script's cookie at 7 days): a year for "aside", cleared for "back";
     * POST only, signed in only, never cross-site
     */
    public function testTheServerRemembersPutAsideForAYear(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertSame('/compare/launcher-aside', $crawler->filter('.comparison-launcher')->attr('data-comparison-launcher-remember-url-value'));

        $browser->request('POST', '/compare/launcher-aside', ['aside' => '1']);
        self::assertResponseStatusCodeSame(204);
        $cookie = $this->asideCookies($browser)[0] ?? null;
        self::assertNotNull($cookie);
        self::assertSame('1', $cookie->getValue());
        self::assertSame('/', $cookie->getPath());
        self::assertFalse($cookie->isHttpOnly(), 'The script overwrites the same cookie.');
        self::assertGreaterThan(300 * 86400, $cookie->getExpiresTime() - self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now()->getTimestamp());

        $crawler = $browser->request('GET', '/en/hub');
        self::assertStringContainsString('is-aside', (string) $crawler->filter('.comparison-launcher')->attr('class'));

        $browser->request('POST', '/compare/launcher-aside', ['aside' => '0']);
        self::assertResponseStatusCodeSame(204);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertStringNotContainsString('is-aside', (string) $crawler->filter('.comparison-launcher')->attr('class'));

        $browser->request('GET', '/compare/launcher-aside');
        self::assertResponseStatusCodeSame(405);

        $browser->request('POST', '/compare/launcher-aside', ['aside' => '1'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->asideCookies($browser));

        $browser->getCookieJar()->clear();
        $browser->request('POST', '/compare/launcher-aside', ['aside' => '1']);
        self::assertNotSame(204, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->asideCookies($browser));
    }

    /**
     * @return list<\Symfony\Component\HttpFoundation\Cookie>
     */
    private function asideCookies(KernelBrowser $browser): array
    {
        return array_values(array_filter(
            $browser->getResponse()->headers->getCookies(),
            static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => $cookie->getName() === ComparisonLineUp::LAUNCHER_ASIDE_COOKIE,
        ));
    }

    private function page(null|string $viewer, string $url, null|KernelBrowser $browser = null): Crawler
    {
        $browser ??= self::createClient();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        } else {
            $browser->getCookieJar()->clear();
        }

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function fixturePairId(KernelBrowser $browser): string
    {
        $teamId = $browser->getContainer()->get(Connection::class)->fetchOne(
            'SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id',
            ['id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        self::assertIsString($teamId);

        return $teamId;
    }
}
