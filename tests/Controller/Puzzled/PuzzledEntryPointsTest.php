<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The entry points of Puzzled 2026 (docs/features/feature_flags.md "PUZZLED_2026" + "PUZZLED_2026_ANNOUNCEMENT"): the
 * menu row (web avatar dropdown, the apps' "You" page and an older shell's More page - one list,
 * _account_menu_items.html.twig), the card on the Hub (the signed-in Home of the web and the apps), the banner on the
 * player's OWN profile and the web-only announcement modal. All of them ask puzzled_visible(): while dark only an admin
 * gets them; once the flag is on every signed-in player; a guest never. Whoever the gate keeps out gets no trace in the
 * HTML - not a hidden element, not the story's URL, not the name.
 */
final class PuzzledEntryPointsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string STORY_URL = '/en/puzzled/2026';
    private const string ORDINARY_PAGE = '/en/faq';
    private const string MODAL = '#announcement-modal[data-autoshow-modal-name-value="puzzled_2026"]';

    private const string ANONYMOUS = 'anonymous';
    private const string PLAYER = 'player';
    private const string ADMIN = 'admin';

    /** The viewers: fixture players of .claude/fixtures.md */
    private const array VIEWERS = [
        self::ANONYMOUS => null,
        self::PLAYER => PlayerFixture::PLAYER_REGULAR,
        self::ADMIN => PlayerFixture::PLAYER_ADMIN,
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool, string, bool}>
     */
    public static function viewers(): iterable
    {
        foreach ([false, true] as $flag) {
            foreach (array_keys(self::VIEWERS) as $viewer) {
                // While dark only an admin; once on, every signed-in player - a guest never
                $expected = $viewer === self::ADMIN || ($flag && $viewer === self::PLAYER);

                yield sprintf('flag %s, %s', $flag ? 'on' : 'off', $viewer) => [$flag, $viewer, $expected];
            }
        }
    }

    #[DataProvider('viewers')]
    public function testTheEntryPointsFollowTheGate(bool $flag, string $viewer, bool $expected): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', $flag);
        $browser = self::createClient();
        $player = self::VIEWERS[$viewer];

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        // Web: the avatar panel on any page, the Hub card, the own profile's banner
        $pages = [
            // Phase 1b: the avatar panel (the You page's list, "Your puzzling")
            'web menu' => [self::ORDINARY_PAGE, [], '[data-testid="account-panel-puzzling"] a[data-testid="menu-puzzled"]'],
            'Hub card' => ['/en/hub', [], '[data-testid="puzzled-entry-hub"] a.puzzled-entry__title'],
            'Hub card in the app' => ['/en/hub', ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')], '[data-testid="puzzled-entry-hub"] a.puzzled-entry__title'],
        ];

        if ($player !== null) {
            $pages['own profile banner'] = ['/en/player-profile/' . $player, [], '[data-testid="puzzled-entry-profile"] a.puzzled-entry__title'];
            // The apps: the "You" page of a top-bar shell, the More page of an older one - tiles of the same list
            $pages['the apps\' "You" page'] = ['/native/en/you', ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')], '[data-testid="native-you-puzzling"] a.native-menu-tile[href="' . self::STORY_URL . '"]'];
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

        // The marketing homepage has no entry point of its own (its signed-in variant links to the Hub, where the card
        // is) - a guest at the domain root and a signed-in player on a locale path see nothing of it while kept out
        if ($expected === false) {
            // (the domain root sends a signed-in player to the Hub)
            foreach ($player === null ? ['/', '/cs'] : ['/cs'] as $url) {
                $crawler = $browser->request('GET', $url);
                self::assertSame(200, $browser->getResponse()->getStatusCode(), $url);
                self::assertNoTraceOfTheFeature($crawler, $browser, "homepage {$url}");
            }
        }
    }

    public function testOnTheWebTheLinksLeaveTurboOutInTheAppsTheyAreVisits(): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', true);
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
        $this->overrideFeatureFlagEnv('PUZZLED_2026', true);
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
        self::assertCount(1, $crawler->filter('[data-testid="account-panel-puzzling"] a[data-testid="menu-puzzled"][href="' . self::STORY_URL . '"]'));
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function someoneElsesProfile(): iterable
    {
        foreach ([false, true] as $flag) {
            yield sprintf('flag %s, an admin on a player\'s profile', $flag ? 'on' : 'off') => [$flag, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR];
        }

        yield 'flag on, a player on an admin\'s profile' => [true, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN];
        yield 'flag on, a player on another player\'s profile' => [true, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES];
    }

    #[DataProvider('someoneElsesProfile')]
    public function testTheBannerIsOnlyOnTheOwnProfile(bool $flag, string $viewer, string $profile): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', $flag);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $viewer);

        $crawler = $browser->request('GET', '/en/player-profile/' . $profile);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-entry-profile"]'));
        // Only the viewer's own menu row links to the story - nothing inside the page
        self::assertCount(0, $crawler->filter('main a[href="' . self::STORY_URL . '"]'));
    }

    /**
     * The announcement modal: its own switch (PUZZLED_2026_ANNOUNCEMENT), off by default, AND the gate.
     *
     * @return iterable<string, array{bool, bool, string, string|null, bool}>
     */
    public static function announcementCases(): iterable
    {
        $ios = NativeChromeTest::ios('button', 'auth-state', 'top-bar');

        // Members (no free trial offer in the way); the XP launch modal they saw long ago (XpLaunchRevealSeenFixture)
        yield 'switch off, flag on' => [false, true, PlayerFixture::PLAYER_WITH_STRIPE, null, false];
        yield 'switch off, flag off, admin' => [false, false, PlayerFixture::PLAYER_ADMIN, null, false];
        yield 'switch on, flag off: dark for a player' => [true, false, PlayerFixture::PLAYER_WITH_STRIPE, null, false];
        yield 'switch on, flag off: an admin sees what the gate shows them' => [true, false, PlayerFixture::PLAYER_ADMIN, null, true];
        yield 'switch on, flag on' => [true, true, PlayerFixture::PLAYER_WITH_STRIPE, null, true];
        yield 'switch on, flag on, the iOS app: never' => [true, true, PlayerFixture::PLAYER_WITH_STRIPE, $ios, false];
        yield 'switch on, flag on, the Android app: never' => [true, true, PlayerFixture::PLAYER_WITH_STRIPE, NativeChromeTest::android('button', 'auth-state', 'top-bar'), false];
    }

    #[DataProvider('announcementCases')]
    public function testTheAnnouncementModal(bool $switch, bool $flag, string $player, null|string $userAgent, bool $expected): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', $flag);
        $this->overrideFeatureFlagEnv('PUZZLED_2026_ANNOUNCEMENT', $switch);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);
        $server = $userAgent !== null ? ['HTTP_USER_AGENT' => $userAgent] : [];

        $crawler = $browser->request('GET', self::ORDINARY_PAGE, server: $server);
        self::assertResponseIsSuccessful();
        $modal = $crawler->filter(self::MODAL);

        if ($expected === false) {
            self::assertCount(0, $modal);

            return;
        }

        self::assertCount(1, $modal);
        self::assertSame(self::STORY_URL, $modal->filter('a[data-testid="puzzled-announcement-watch"]')->attr('href'));
        self::assertStringContainsString('Puzzled 2026', $modal->filter('#announcement-modal-title')->text());

        // Once per player, ever
        $crawler = $browser->request('GET', '/en/hub', server: $server);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#announcement-modal'));
    }

    public function testNoAnnouncementForAGuest(): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', true);
        $this->overrideFeatureFlagEnv('PUZZLED_2026_ANNOUNCEMENT', true);
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::ORDINARY_PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::MODAL));
        self::assertNoTraceOfTheFeature($crawler, $browser, self::ORDINARY_PAGE);
    }

    private static function assertNoTraceOfTheFeature(Crawler $crawler, KernelBrowser $browser, string $where): void
    {
        $html = (string) $browser->getResponse()->getContent();

        self::assertStringNotContainsString('/puzzled/', $html, "{$where}: the story's URL is in the page");
        self::assertStringNotContainsString('Puzzled 2026', $html, "{$where}: the name is in the page");
        self::assertCount(0, $crawler->filter('[data-testid^="puzzled-"], [data-testid="menu-puzzled"]'), $where);
    }
}
