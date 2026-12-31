<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The long-press link menu (docs/features/mobile-apps/native-chrome.md "Link menu", bridge component `link-menu`):
 * which URLs get no menu (path configuration `link_menu: false`) and that only a shell advertising the component gets
 * the page's half - html.native-link-menu (the CSS that lets a link's long press through) and, on Android, the
 * controller that asks the shell. Installed builds without the component and the web stay as they were.
 */
final class NativeLinkMenuTest extends WebTestCase
{
    private const string IOS_WITH_MENU = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1300; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar share haptic link-menu]';
    private const string ANDROID_WITH_MENU = 'MySpeedPuzzling Android/1.0.0; build/1300; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar overlay share haptic link-menu]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    private const string ANDROID_WITHOUT_MENU = 'MySpeedPuzzling Android/1.0.0; build/1240; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar overlay share haptic]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        // The sign-in funnel, signing out and the e-mailed link's check
        yield 'sign in' => ['/login', false];
        yield 'sign in with a return' => ['/login?return=/native/after-sign-in', false];
        yield 'register' => ['/register', false];
        yield 'sign out' => ['/logout', false];
        yield 'sign-in link check' => ['/login-link/check?user=a&expires=1&hash=b', false];
        // A secret in the path or in the query
        yield 'password reset' => ['/password-reset/abc123', false];
        yield 'account deletion' => ['/delete-account/abc123', false];
        yield 'participant claim' => ['/en/claim/abc123', false];
        yield 'competitor page' => ['/soutezit/abc123', false];
        yield 'e-mail preferences' => ['/nastaveni-emailu/abc123', false];
        yield 'signed unsubscribe' => ['/en/message-emails/unsubscribe/' . PlayerFixture::PLAYER_REGULAR . '?_expiration=1&_hash=abc', false];
        yield 'verify e-mail' => ['/verify-email?token=abc', false];
        // The app's own pages, the system-browser hand-off, downloads
        yield 'menu sheet' => ['/native/en/menu', false];
        yield 'tab start' => ['/native/tab/home', false];
        yield 'browser ticket' => ['/native/browser/t/abc', false];
        yield 'result image' => ['/result-image/' . PlayerFixture::PLAYER_REGULAR, false];
        yield 'puzzle qr code' => ['/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/qr-code.png', false];
        // Pages worth opening, sharing and copying
        yield 'puzzle' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, true];
        yield 'player' => ['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, true];
        yield 'puzzle list with a search' => ['/en/puzzle?search=code', true];
        yield 'events' => ['/en/events', true];
        yield 'terms' => ['/en/terms-of-service', true];
    }

    #[DataProvider('urls')]
    public function testThePathConfigurationSwitchesTheMenuOffForTheseUrls(string $url, bool $menu): void
    {
        foreach (['ios', 'android'] as $platform) {
            $browser = self::createClient();
            $browser->request('GET', "/native/path-configuration/{$platform}_v1.json");

            /** @var array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
            $configuration = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $off = false;

            foreach ($configuration['rules'] as $rule) {
                if (($rule['properties']['link_menu'] ?? null) !== false) {
                    continue;
                }

                foreach ($rule['patterns'] as $pattern) {
                    $off = $off || preg_match('#' . str_replace('#', '\#', $pattern) . '#u', $url) === 1;
                }
            }

            self::assertSame(!$menu, $off, "{$platform}: {$url}");
            self::ensureKernelShutdown();
        }
    }

    /**
     * Found from the router: a new claim or confirmation link needs no list to be covered
     */
    public function testRoutesWithASecretInTheirPathAreFoundByThemselves(): void
    {
        self::bootKernel();
        $routes = self::getContainer()->get(NativePathConfiguration::class)->routesWithSecretInPath();

        foreach (['password_reset', 'confirm_account_deletion', 'participant_claim', 'participant_claim_link', 'compete_page', 'email_preferences', 'newsletter_unsubscribe', 'native_browser_ticket_open', 'photo_stash_preview'] as $route) {
            self::assertContains($route, $routes);
        }

        self::assertNotContains('puzzle_detail', $routes);
    }

    /**
     * The page exists before the apps know its address (1.6.0): the list the versions out there get stays as it was
     */
    public function testAPageWaitingForTheAppsIsNotInTheirListYet(): void
    {
        self::bootKernel();
        $configuration = self::getContainer()->get(NativePathConfiguration::class);

        self::assertContains('stopwatch_join', $configuration->routesWithSecretInPath());

        foreach ([Platform::Ios, Platform::Android] as $platform) {
            self::assertStringNotContainsString('^/s/', json_encode($configuration->for($platform), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    public function testOnlyAShellWithTheComponentGetsThePagesHalf(): void
    {
        $page = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;

        $html = $this->page($page, self::IOS_WITH_MENU);
        self::assertStringContainsString('native-link-menu"', $html);
        // iOS asks WebKit itself: no page script
        self::assertStringNotContainsString('data-controller="native-link-menu"', $html);

        $html = $this->page($page, self::ANDROID_WITH_MENU);
        self::assertStringContainsString('native-link-menu"', $html);
        self::assertStringContainsString('<div hidden data-controller="native-link-menu"></div>', $html);

        // The testers' builds and the web: nothing
        foreach ([self::ANDROID_WITHOUT_MENU, 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'] as $userAgent) {
            self::assertStringNotContainsString('native-link-menu', $this->page($page, $userAgent));
        }
    }

    /**
     * The long-press image menu (native-chrome.md "Image menu", bridge component `image-menu`): Android's WebView shows
     * nothing on a picture's long press, so only an Android shell with the component gets the page's controller - iOS
     * keeps WebKit's own Copy / Save / Share, older builds and the web nothing
     */
    public function testOnlyAnAndroidShellWithTheImageMenuGetsItsController(): void
    {
        $page = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $element = '<div hidden data-controller="native-image-menu"></div>';

        self::assertStringContainsString($element, $this->page($page, str_replace('link-menu]', 'link-menu image-menu]', self::ANDROID_WITH_MENU)));

        foreach (
            [
            str_replace('link-menu]', 'link-menu image-menu]', self::IOS_WITH_MENU),
            self::ANDROID_WITH_MENU,
            self::ANDROID_WITHOUT_MENU,
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
            ] as $userAgent
        ) {
            self::assertStringNotContainsString('native-image-menu', $this->page($page, $userAgent));
        }
    }

    /**
     * A popular row's name link carries the ⋯ menu's first two actions for the shell's menu - only in a shell with the
     * component (`puzzle/_popular_row.html.twig`)
     */
    public function testAPopularRowGivesTheShellItsActions(): void
    {
        foreach ([self::IOS_WITH_MENU, self::ANDROID_WITH_MENU] as $userAgent) {
            $crawler = new Crawler($this->page('/en/puzzle', $userAgent));
            $links = $crawler->filter('a.popular-row-name[data-native-link-menu-actions]');
            self::assertGreaterThan(0, $links->count());
            self::assertCount($crawler->filter('a.popular-row-name')->count(), $links);

            $link = $links->first();
            $puzzleId = (string) preg_replace('#^/en/puzzle/#', '', (string) $link->attr('href'));
            /** @var list<array{title: string, url: string, icon: string}> $actions */
            $actions = json_decode((string) $link->attr('data-native-link-menu-actions'), true, flags: JSON_THROW_ON_ERROR);

            self::assertSame([
                ['title' => 'Add a time', 'url' => "/en/puzzle-add/{$puzzleId}", 'icon' => 'add'],
                ['title' => 'Stopwatch', 'url' => "/en/puzzle-stopwatch/{$puzzleId}", 'icon' => 'stopwatch'],
            ], $actions);
        }

        foreach ([self::ANDROID_WITHOUT_MENU, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15'] as $userAgent) {
            $crawler = new Crawler($this->page('/en/puzzle', $userAgent));
            self::assertGreaterThan(0, $crawler->filter('a.popular-row-name')->count());
            self::assertCount(0, $crawler->filter('[data-native-link-menu-actions]'));
        }
    }

    private function page(string $url, string $userAgent): string
    {
        self::ensureKernelShutdown();
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $browser->getResponse()->getContent();
    }
}
