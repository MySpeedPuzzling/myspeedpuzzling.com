<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The entry points of Puzzled 2026 (docs/features/puzzled-2026.md): the menu row (web avatar dropdown, the apps' "You"
 * page and an older shell's More page - one list, _account_menu_items.html.twig), the card on the Hub (the signed-in
 * Home of the web and the apps) and the banner on the player's OWN profile - no announcement modal (removed
 * 2026-12-11, the Hub card announces it). All of them ask puzzled_visible(): every signed-in player
 * (a year without a solve yet gets the community tier), a guest never - a guest gets the community's card on the guest
 * Home (puzzled_community_card_shown()). Whoever the gate keeps out gets no trace in the HTML - not a hidden element,
 * not the story's URL, not the name.
 */
final class PuzzledEntryPointsTest extends WebTestCase
{
    private const string STORY_URL = '/en/puzzled/2026';
    private const string ORDINARY_PAGE = '/en/faq';

    private const string ANONYMOUS = 'anonymous';
    private const string PLAYER = 'player';
    private const string ADMIN = 'admin';

    /** The viewers: fixture players of .claude/fixtures.md */
    private const array VIEWERS = [
        self::ANONYMOUS => null,
        self::PLAYER => PlayerFixture::PLAYER_REGULAR,
        self::ADMIN => PlayerFixture::PLAYER_ADMIN,
    ];

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function viewers(): iterable
    {
        foreach (array_keys(self::VIEWERS) as $viewer) {
            // Every signed-in player (a year without a solve yet too: the community tier) - a guest never: a guest has the
        // community's card on the guest Home instead
            yield $viewer => [$viewer, $viewer !== self::ANONYMOUS];
        }
    }

    #[DataProvider('viewers')]
    public function testTheEntryPointsFollowTheGate(string $viewer, bool $expected): void
    {
        $browser = self::createClient();
        $player = self::VIEWERS[$viewer];

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        // Web: the avatar dropdown on any page, the Hub card, the own profile's banner
        $pages = [
            'web menu' => [self::ORDINARY_PAGE, [], '.navbar-avatar-toggle + .dropdown-menu a.dropdown-item[data-testid="menu-puzzled"]'],
            'Hub card' => ['/en/hub', [], '[data-testid="puzzled-entry-hub"] a.puzzled-entry__title'],
            'Hub card in the app' => ['/en/hub', ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')], '[data-testid="puzzled-entry-hub"] a.puzzled-entry__title'],
        ];

        if ($player !== null) {
            $pages['own profile banner'] = ['/en/player-profile/' . $player, [], '[data-testid="puzzled-entry-profile"] a.puzzled-entry__title'];
            // The apps: the "You" page of a top-bar shell, the More page of an older one - tiles of the same list
            $pages['the apps\' "You" page'] = ['/native/en/you', ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')], '[data-testid="native-you-account"] a.native-menu-tile[href="' . self::STORY_URL . '"]'];
            $pages['an older shell\'s More page'] = ['/native/en/more', ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state')], 'a.native-menu-tile[href="' . self::STORY_URL . '"]'];
        }

        foreach ($pages as $surface => [$url, $server, $selector]) {
            $crawler = $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful("{$surface}: {$url}");
            $entry = $crawler->filter($selector);

            if ($expected) {
                self::assertCount(1, $entry, "{$surface}: the entry point is missing");
                self::assertSame(self::STORY_URL, $entry->attr('href'), $surface);
                self::assertStringContainsString('Puzzled 2026', $entry->text(), $surface);

                continue;
            }

            self::assertCount(0, $entry, "{$surface}: shown to a viewer the gate keeps out");
            self::assertNoTraceOfTheFeature($crawler, $browser, "{$surface}: {$url}");
        }

        // The guest Home - the marketing homepage and the apps' welcome page - carries the community's card for a guest
        // (the community's year at the story's own URL, Jan 2026-12-19); a signed-in player on a locale path of the
        // homepage has their own card on the Hub, not this one (the domain root sends them to the Hub)
        $guestPages = $player === null
            ? ['/' => '/en/puzzled/2026', '/cs' => '/cs/puzzled/2026', '/native/en/welcome' => '/en/puzzled/2026']
            : ['/cs' => null];

        foreach ($guestPages as $url => $storyUrl) {
            $server = str_starts_with($url, '/native/') ? ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')] : [];
            $crawler = $browser->request('GET', $url, server: $server);
            self::assertSame(200, $browser->getResponse()->getStatusCode(), $url);
            $card = $crawler->filter('[data-testid="puzzled-entry-guest"] a.puzzled-entry__title');

            if ($storyUrl === null) {
                self::assertCount(0, $card, "homepage {$url}: the guest's card for a signed-in player");

                continue;
            }

            self::assertCount(1, $card, "{$url}: the guest's card is missing");
            self::assertSame($storyUrl, $card->attr('href'), $url);
            self::assertCount(0, $crawler->filter('[data-testid="puzzled-entry-guest"] button'), "{$url}: no × without a player");
        }
    }

    public function testOnTheWebTheLinksLeaveTurboOutInTheAppsTheyAreVisits(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The story is a standalone page with its own assets: a Turbo visit would load it twice on the web
        $crawler = $browser->request('GET', '/en/hub');
        self::assertSame('false', $crawler->filter('[data-testid="puzzled-entry-hub"] a.puzzled-entry__title')->attr('data-turbo'));
        self::assertSame('false', $crawler->filter('a[data-testid="menu-puzzled"]')->attr('data-turbo'));

        // The apps need the Turbo visit: the path configuration opens it as the full-screen story modal
        $crawler = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertNull($crawler->filter('[data-testid="puzzled-entry-hub"] a.puzzled-entry__title')->attr('data-turbo'));

        // A tile of the apps carries the short name only
        $crawler = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertSame('Puzzled 2026', trim($crawler->filter('a.native-menu-tile[href="' . self::STORY_URL . '"]')->text()));
        self::assertNull($crawler->filter('a.native-menu-tile[href="' . self::STORY_URL . '"]')->attr('data-turbo'));

        // The ☰ sheet of a top-bar shell is about the site: the player's own items are on the "You" page
        $crawler = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href="' . self::STORY_URL . '"]'));
    }

    public function testHiddenCardStaysHiddenAndTheMenuKeepsTheStory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-entry-hub"] button.puzzled-entry__close'));

        // × posts the hint (dismiss-hint) - hidden for good, on the Hub and the own profile, on every device
        $browser->request('POST', '/en/dismiss-hint', ['type' => 'puzzled_2026_entry']);
        self::assertResponseStatusCodeSame(204);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-entry-hub"]'));
        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-entry-profile"]'));

        // The story stays where the ×'s label says: the account menu
        $crawler = $browser->request('GET', self::ORDINARY_PAGE);
        self::assertCount(1, $crawler->filter('a.dropdown-item[data-testid="menu-puzzled"][href="' . self::STORY_URL . '"]'));
    }

    /**
     * The site leads to the story through 15 January 2027 by the player's own calendar, by Prague's for a guest
     *
     * @return iterable<string, array{null|string, string, bool}>
     */
    public static function endOfTheSeason(): iterable
    {
        yield 'Auckland, its last minute' => ['Pacific/Auckland', '2027-01-15 10:59:00', true];
        yield 'Auckland, 16 January' => ['Pacific/Auckland', '2027-01-15 11:00:00', false];
        yield 'Los Angeles, its last minute, after the freeze' => ['America/Los_Angeles', '2027-01-16 07:59:00', true];
        yield 'Los Angeles, 16 January' => ['America/Los_Angeles', '2027-01-16 08:00:00', false];
        yield 'a player without a time zone, the last minute in Prague' => ['', '2027-01-15 22:59:00', true];
        yield 'a player without a time zone, 16 January in Prague' => ['', '2027-01-15 23:00:00', false];
        yield 'a guest, the last minute in Prague' => [null, '2027-01-15 22:59:00', true];
        yield 'a guest, 16 January in Prague' => [null, '2027-01-15 23:00:00', false];
    }

    #[DataProvider('endOfTheSeason')]
    public function testTheCardsAndTheMenuRowLeaveAfterTheirLastDayAndTheStoryStays(null|string $timezone, string $now, bool $shown): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = $browser->getContainer();
        $container->set(ClockInterface::class, new MockClock($now . ' UTC'));
        $app = ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')];

        if ($timezone === null) {
            $entries = [
                ['/', [], '[data-testid="puzzled-entry-guest"]'],
                ['/native/en/welcome', $app, '[data-testid="puzzled-entry-guest"]'],
            ];
        } else {
            $container->get(Connection::class)->executeStatement(
                'UPDATE player SET timezone = :timezone WHERE id = :id',
                ['timezone' => $timezone === '' ? null : $timezone, 'id' => PlayerFixture::PLAYER_REGULAR],
            );
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $entries = [
                ['/en/hub', [], '[data-testid="puzzled-entry-hub"]'],
                ['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, [], '[data-testid="puzzled-entry-profile"]'],
                [self::ORDINARY_PAGE, [], '.navbar-avatar-toggle + .dropdown-menu a[data-testid="menu-puzzled"]'],
                ['/native/en/you', $app, 'a.native-menu-tile[href="' . self::STORY_URL . '"]'],
                ['/native/en/more', ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state')], 'a.native-menu-tile[href="' . self::STORY_URL . '"]'],
            ];
        }

        foreach ($entries as [$url, $server, $entry]) {
            $crawler = $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful($url);
            self::assertCount($shown ? 1 : 0, $crawler->filter($entry), $url);

            if ($shown === false) {
                self::assertCount(0, $crawler->filter('a[href*="/puzzled/2026"]'), $url . ': nothing leads there any more');
            }
        }

        $browser->request('GET', self::STORY_URL);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function someoneElsesProfile(): iterable
    {
        yield 'an admin on a player\'s profile' => [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR];
        yield 'a player on an admin\'s profile' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN];
        yield 'a player on another player\'s profile' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES];
    }

    #[DataProvider('someoneElsesProfile')]
    public function testTheBannerIsOnlyOnTheOwnProfile(string $viewer, string $profile): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $viewer);

        $crawler = $browser->request('GET', '/en/player-profile/' . $profile);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-entry-profile"]'));
        // Only the viewer's own menu row links to the story - nothing inside the page
        self::assertCount(0, $crawler->filter('main a[href="' . self::STORY_URL . '"]'));
    }

    private static function assertNoTraceOfTheFeature(Crawler $crawler, KernelBrowser $browser, string $where): void
    {
        $html = (string) $browser->getResponse()->getContent();

        self::assertStringNotContainsString('/puzzled/', $html, "{$where}: the story's URL is in the page");
        self::assertStringNotContainsString('Puzzled 2026', $html, "{$where}: the name is in the page");
        self::assertCount(0, $crawler->filter('[data-testid^="puzzled-"], [data-testid="menu-puzzled"]'), $where);
    }
}
