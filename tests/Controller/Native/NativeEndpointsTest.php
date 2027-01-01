<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Controller\Native\NativeSignInGateController;
use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The server side of the native apps (docs/features/mobile-apps/README.md phase 1): the Hotwire Native path
 * configuration, the tabs' start URLs and the guest welcome page.
 */
final class NativeEndpointsTest extends WebTestCase
{
    /**
     * @return array{settings: array<string, mixed>, rules: list<array{patterns: list<string>, properties: array<string, mixed>}>}
     */
    private function pathConfiguration(KernelBrowser $browser, string $platform): array
    {
        $browser->request('GET', "/native/path-configuration/{$platform}_v1.json");
        self::assertResponseIsSuccessful();

        $response = $browser->getResponse();
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $response->headers->getCacheControlDirective('max-age'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));

        /** @var array{settings: array<string, mixed>, rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
        $configuration = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $configuration;
    }

    public function testThePathConfigurationOfBothApps(): void
    {
        $browser = self::createClient();

        $ios = $this->pathConfiguration($browser, 'ios');
        self::assertSame(['.*'], $ios['rules'][0]['patterns']);
        self::assertSame(['context' => 'default', 'pull_to_refresh_enabled' => true], $ios['rules'][0]['properties']);

        $android = $this->pathConfiguration($browser, 'android');
        self::assertSame('hotwire://fragment/web', $android['rules'][0]['properties']['uri']);
        self::assertSame('hotwire://fragment/web/modal/sheet', $this->propertiesFor($android, '/login')['uri']);

        // Same rules apart from the Android destinations, Android's own `replace_root` of the sign-in link's landing
        // (testTheAndroidSignInLinkLandingStartsTheMeTabOver), the menu's drawer (testTheMenuOpensAsADrawerOnAndroid) and puzzle
        // chess over the whole screen (testPuzzleChessOpensOverTheWholeScreenOnAndroidOnly)
        $drawerRules = array_values(array_filter($android['rules'], static fn (array $rule): bool => ($rule['properties']['uri'] ?? null) === NativePathConfiguration::ANDROID_DRAWER_URI));
        self::assertCount(1, $drawerRules);
        $chessRules = array_values(array_filter($android['rules'], static fn (array $rule): bool => in_array('^/en/puzzle-chess(?:\?.*)?$', $rule['patterns'], true)));
        self::assertCount(1, $chessRules);
        $androidOnly = [['^/native/signed-in(?:\?.*)?$'], $drawerRules[0]['patterns'], $chessRules[0]['patterns']];
        // `add_form`: the blank form on iOS, the one for one puzzle too on Android (NativeNoDeadTapsTest)
        $sharedRules = static fn (array $rules): array => array_values(array_filter($rules, static fn (array $rule): bool => !isset($rule['properties']['add_form'])));
        self::assertSame(array_column($sharedRules($ios['rules']), 'patterns'), array_values(array_filter(
            array_column($sharedRules($android['rules']), 'patterns'),
            static fn (array $patterns): bool => !in_array($patterns, $androidOnly, true),
        )));
        self::assertContains($androidOnly[0], array_column($android['rules'], 'patterns'));

        $browser->request('GET', '/native/path-configuration/windows_v1.json');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSignInFunnelOpensAsAModal(): void
    {
        $browser = self::createClient();
        $configuration = $this->pathConfiguration($browser, 'ios');

        foreach (['/login', '/login?return=/en/hub', '/register', '/register/social', '/login-link', '/login-link/sent', '/verify-code', '/password-reset', '/password-reset/sent', '/password-reset/abc123'] as $url) {
            $properties = $this->propertiesFor($configuration, $url);
            self::assertSame('modal', $properties['context'], $url);
            self::assertFalse($properties['pull_to_refresh_enabled'], $url);
        }

        // Every locale of every modal route, built by the router
        $router = $browser->getContainer()->get(RouterInterface::class);
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            if (!in_array(is_string($canonical) ? $canonical : $name, NativePathConfiguration::MODAL_ROUTES, true)) {
                continue;
            }

            $path = (string) preg_replace('/\{[^}]+\}/', 'x1', $route->getPath());
            self::assertSame('modal', $this->propertiesFor($configuration, $path)['context'], $path);
        }

        // Terms and privacy too: from the sign-up modal they stack on it, Back returns to the form
        foreach (['/en/terms-of-service', '/en/privacy-policy'] as $url) {
            self::assertSame('modal', $this->propertiesFor($configuration, $url)['context'], $url);
        }

        foreach (['/en/hub', '/', '/en/puzzle', '/login-link-x', '/login/social/google', '/en/membership', '/welcome', '/native/en/sign-in/add', '/native/ja/ログイン/profile'] as $url) {
            self::assertSame('default', $this->propertiesFor($configuration, $url)['context'], $url);
        }
    }

    public function testFormsAndTheStopwatchKeepTheirInputOnAPull(): void
    {
        $configuration = $this->pathConfiguration(self::createClient(), 'android');

        foreach (['/en/puzzle-add', '/de/puzzle-hinzufuegen/0199a1b2-c3d4', '/en/puzzle-add?puzzle=1', '/ja/パズル追加', '/ja/' . rawurlencode('パズル追加'), '/en/stopwatch/abc'] as $url) {
            self::assertFalse($this->propertiesFor($configuration, $url)['pull_to_refresh_enabled'], $url);
            self::assertSame('default', $this->propertiesFor($configuration, $url)['context'], $url);
        }

        self::assertTrue($this->propertiesFor($configuration, '/en/puzzle')['pull_to_refresh_enabled']);

        // Night 2026-12-04: clocks, the chat and the typed forms - by the whole path, never their list or detail page
        $conversation = '/en/messages/0190aaaa-0000-7000-8000-000000000001';
        foreach ([$conversation, '/cs/messages/0190aaaa-0000-7000-8000-000000000001', '/en/edit-profile', '/en/edit-time/0190aaaa', '/en/compete/abc123', '/en/live-results/0190aaaa', '/en/round-stopwatch/0190aaaa', '/en/my-data', '/en/feedback?url=/en/hub', '/en/puzzle/018d0002-0000-0000-0000-000000000001/suggest-change', '/de/new-event/basics', '/en/multiscan'] as $url) {
            self::assertFalse($this->propertiesFor($configuration, $url)['pull_to_refresh_enabled'], $url);
        }

        foreach (['/en/messages', '/en/puzzle/018d0002-0000-0000-0000-000000000001', '/en/player-profile/018d0000-0000-0000-0000-000000000001', '/en/hub', '/en/notifications', '/en/competitor/0190aaaa', '/de/puzzle'] as $url) {
            self::assertTrue($this->propertiesFor($configuration, $url)['pull_to_refresh_enabled'], $url);
        }
    }

    public function testEveryListedNoPullRouteExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $names = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $names[] = is_string($canonical) ? $canonical : $name;
        }

        foreach ([...NativePathConfiguration::NO_PULL_TO_REFRESH_ROUTES, ...NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES] as $listed) {
            self::assertContains($listed, $names, "{$listed} is not a route - a renamed route would quietly get its pull-to-refresh back");
        }
    }

    public function testTheMenuSheetOpensAtHalfHeightOnIos(): void
    {
        $browser = self::createClient();

        self::assertSame('medium', $this->propertiesFor($this->pathConfiguration($browser, 'ios'), '/native/en/menu')['modal_style'] ?? null);
        self::assertArrayNotHasKey('modal_style', $this->propertiesFor($this->pathConfiguration($browser, 'android'), '/native/en/menu'));
        // The sign-in sheet stays full height (the keyboard)
        self::assertArrayNotHasKey('modal_style', $this->propertiesFor($this->pathConfiguration($browser, 'ios'), '/login'));
    }

    /**
     * Puzzle Q&A's forms (docs/features/home-feed/phase-5-puzzle-qa.md D-app-forms): asking, a tip and editing open as a
     * modal at the default detent (no `modal_style`), never refreshed by a pull (the typed text) - on both platforms, in
     * every locale; the Q&A page and the question page next to them stay pushed pages
     */
    public function testThePuzzleQaFormsOpenAsAModalWithoutPullToRefresh(): void
    {
        $browser = self::createClient();
        $router = $browser->getContainer()->get(RouterInterface::class);
        $puzzle = '018d0003-0000-0000-0000-000000000007';
        $listed = [];

        foreach (['ios', 'android'] as $platform) {
            $configuration = $this->pathConfiguration($browser, $platform);

            foreach ($router->getRouteCollection()->all() as $name => $route) {
                $canonical = $route->getDefault('_canonical_route');
                $canonical = is_string($canonical) ? $canonical : $name;

                if (!in_array($canonical, NativePathConfiguration::QA_FORM_ROUTES, true)) {
                    continue;
                }

                $listed[$canonical] = true;
                $path = (string) preg_replace_callback('/\{([^}]+)\}/', static fn (array $match): string => $match[1] === '_locale' ? 'en' : $puzzle, $route->getPath());

                foreach ([$path, $path . '?return=/en/puzzle/' . $puzzle] as $url) {
                    $properties = $this->propertiesFor($configuration, $url);
                    self::assertSame('modal', $properties['context'], "{$platform} {$url}");
                    self::assertFalse($properties['pull_to_refresh_enabled'], "{$platform} {$url}");
                    self::assertArrayNotHasKey('modal_style', $properties, "{$platform} {$url}: the default detent (the keyboard)");
                }
            }

            foreach (['/en/puzzle/' . $puzzle . '/tips-and-questions', '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=tips', '/en/puzzle/' . $puzzle . '/questions/' . $puzzle, '/en/puzzle/' . $puzzle] as $url) {
                self::assertSame('default', $this->propertiesFor($configuration, $url)['context'], "{$platform} {$url}");
            }
        }

        // Every listed name is a route - a renamed one would quietly become a pushed page
        self::assertSame(NativePathConfiguration::QA_FORM_ROUTES, array_values(array_filter(NativePathConfiguration::QA_FORM_ROUTES, static fn (string $route): bool => isset($listed[$route]))));
        // ... and among the modal pages the layout renders without the web header
        foreach (NativePathConfiguration::QA_FORM_ROUTES as $route) {
            self::assertContains($route, NativePathConfiguration::ALL_MODAL_ROUTES);
        }
    }

    /**
     * The navigation drawer (Jan 2026-12-11, native-chrome.md "Navigation drawer"): Android opens the menu as a side sheet
     * from the start edge; a build without that destination falls back to the bottom sheet. Every other sheet stays a
     * bottom sheet, and iOS keeps its half-height sheet.
     */
    public function testTheMenuOpensAsADrawerOnAndroid(): void
    {
        $browser = self::createClient();
        $android = $this->pathConfiguration($browser, 'android');

        foreach (['/native/en/menu', '/native/ja/menu'] as $url) {
            $menu = $this->propertiesFor($android, $url);
            self::assertSame('modal', $menu['context'], $url);
            self::assertSame('hotwire://fragment/web/modal/drawer', $menu['uri'], $url);
            self::assertSame('hotwire://fragment/web/modal/sheet', $menu['fallback_uri'], $url);
            self::assertFalse($menu['pull_to_refresh_enabled'], $url);
        }

        foreach (['/native/en/more', '/native/en/community/scope', '/login'] as $url) {
            self::assertArrayNotHasKey('fallback_uri', $this->propertiesFor($android, $url), $url);
            self::assertNotSame('hotwire://fragment/web/modal/drawer', $this->propertiesFor($android, $url)['uri'], $url);
        }

        $ios = $this->propertiesFor($this->pathConfiguration($browser, 'ios'), '/native/en/menu');
        self::assertArrayNotHasKey('uri', $ios);
        self::assertSame('medium', $ios['modal_style'] ?? null);
    }

    /**
     * Puzzled 2026 (FULL_SCREEN_STORY_ROUTES): a full-screen modal whose taps and swipes are the story's - no swipe-down
     * dismiss, no pull; Android the plain web fragment in the modal context, not the bottom sheet. The story's own path
     * and the owner's opt-in public page (the same story, read-only); the card images under it stay default pushes.
     */
    public function testThePuzzledStoryOpensAsAFullScreenModal(): void
    {
        $browser = self::createClient();
        $ios = $this->pathConfiguration($browser, 'ios');
        $android = $this->pathConfiguration($browser, 'android');

        foreach (['/en/puzzled/2026', '/cs/puzzled/2026', '/en/puzzled/2026?as=player1', '/en/puzzled/2026/player1', '/ja/puzzled/2026/Player1'] as $url) {
            $properties = $this->propertiesFor($ios, $url);
            self::assertSame('modal', $properties['context'], $url);
            self::assertSame('full', $properties['modal_style'] ?? null, $url);
            self::assertFalse($properties['modal_dismiss_gesture_enabled'] ?? null, $url);
            self::assertFalse($properties['pull_to_refresh_enabled'], $url);

            $properties = $this->propertiesFor($android, $url);
            self::assertSame('modal', $properties['context'], $url);
            self::assertSame('hotwire://fragment/web', $properties['uri'], $url);
            self::assertFalse($properties['pull_to_refresh_enabled'], $url);
            self::assertArrayNotHasKey('modal_style', $properties, $url);
        }

        foreach (['/en/puzzled/2026/card/story/covers/1.jpg', '/en/puzzled/2026/mosaic/0190a3c4-0000-7000-8000-000000000000/0123456789abcdef.webp', '/en/puzzled', '/en/puzzle'] as $url) {
            self::assertSame('default', $this->propertiesFor($ios, $url)['context'], $url);
            self::assertSame('default', $this->propertiesFor($android, $url)['context'], $url);
        }
    }

    /**
     * The picture editor (docs/features/result-picture.md): over the whole screen, and a finger that moves the label or
     * the photo down never closes it. The share sheet beside it stays a sheet.
     */
    public function testThePictureEditorOpensAsAFullScreenModal(): void
    {
        $browser = self::createClient();
        $editor = '/en/result/018d0006-0000-0000-0000-000000000008/picture';

        $ios = $this->propertiesFor($this->pathConfiguration($browser, 'ios'), $editor);
        self::assertSame(['modal', 'full', false, false], [$ios['context'], $ios['modal_style'] ?? null, $ios['modal_dismiss_gesture_enabled'] ?? null, $ios['pull_to_refresh_enabled']]);

        $configuration = $this->pathConfiguration($browser, 'android');
        $android = $this->propertiesFor($configuration, $editor);
        self::assertSame(['modal', 'hotwire://fragment/web', false], [$android['context'], $android['uri'], $android['pull_to_refresh_enabled']]);
        self::assertNotSame('hotwire://fragment/web', $this->propertiesFor($configuration, '/en/result/018d0006-0000-0000-0000-000000000008/share')['uri'] ?? null);
    }

    /**
     * Puzzle chess (docs/features/puzzle-chess.md): over the whole screen on Android only. The iPhone's ✕ does not ask the page,
     * so the clocks would run on: there it stays an ordinary page, whose Back is held
     */
    public function testPuzzleChessOpensOverTheWholeScreenOnAndroidOnly(): void
    {
        $browser = self::createClient();
        $ios = $this->pathConfiguration($browser, 'ios');
        $android = $this->pathConfiguration($browser, 'android');

        foreach (['/en/puzzle-chess', '/puzzle-sachy', '/ja/パズルチェス', '/ja/' . rawurlencode('パズルチェス'), '/de/puzzle-schach?from=stopwatch'] as $url) {
            $properties = $this->propertiesFor($android, $url);
            self::assertSame(['modal', 'hotwire://fragment/web', false], [$properties['context'], $properties['uri'], $properties['pull_to_refresh_enabled']], $url);
            $properties = $this->propertiesFor($ios, $url);
            self::assertSame('default', $properties['context'], $url);
            self::assertArrayNotHasKey('modal_style', $properties, $url);
        }

        self::assertSame('default', $this->propertiesFor($android, '/en/puzzle-chess-copy')['context']);
    }

    /** The month recap's editor (docs/features/month-recap.md) like the picture editor; what lies under its address is no screen */
    public function testTheMonthRecapOpensAsAFullScreenModal(): void
    {
        $browser = self::createClient();
        $ios = $this->pathConfiguration($browser, 'ios');
        $android = $this->pathConfiguration($browser, 'android');

        foreach (['/en/my-month/2026-12', '/cs/my-month/2026-12'] as $url) {
            $properties = $this->propertiesFor($ios, $url);
            self::assertSame(['modal', 'full', false, false], [$properties['context'], $properties['modal_style'] ?? null, $properties['modal_dismiss_gesture_enabled'] ?? null, $properties['pull_to_refresh_enabled']]);
            $properties = $this->propertiesFor($android, $url);
            self::assertSame(['modal', 'hotwire://fragment/web', false], [$properties['context'], $properties['uri'], $properties['pull_to_refresh_enabled']]);
        }

        self::assertSame('default', $this->propertiesFor($ios, '/en/my-month/2026-12/card')['context']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function guestTabs(): iterable
    {
        yield 'home' => ['home', '/native/de/willkommen'];
        yield 'puzzles' => ['puzzles', '/de/puzzle'];
        // A sign-in gate page, never the sign-in modal itself: a modal cannot be a tab's first screen
        yield 'add' => ['add', '/native/de/anmelden/add'];
        yield 'community' => ['community', '/de/puzzler'];
        yield 'profile' => ['profile', '/native/de/anmelden/profile'];
    }

    #[DataProvider('guestTabs')]
    public function testAGuestTabOpensInTheirLanguage(string $tab, string $destination): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/tab/' . $tab, server: [
            'HTTP_ACCEPT_LANGUAGE' => 'de-AT,de;q=0.9,en;q=0.5',
            'HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android'],
        ]);

        self::assertResponseRedirects($destination, 302);
        $response = $browser->getResponse();
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testWithoutAUsableLanguageTheTabsAreEnglish(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/tab/puzzles', server: ['HTTP_ACCEPT_LANGUAGE' => 'pl-PL']);
        self::assertResponseRedirects('/en/puzzle');

        $browser->request('GET', '/native/tab/puzzles');
        self::assertResponseRedirects('/en/puzzle');

        $browser->request('GET', '/native/tab/settings');
        self::assertResponseStatusCodeSame(404);
    }

    public function testASignedInPlayerGetsTheirPagesInTheirProfileLanguage(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET locale = 'cs' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $expected = [
            'home' => $router->generate('hub', ['_locale' => 'cs']),
            'puzzles' => $router->generate('puzzles', ['_locale' => 'cs']),
            'add' => $router->generate('puzzle_add', ['_locale' => 'cs']),
            'community' => $router->generate('players', ['_locale' => 'cs']),
            // Straight to the profile page - no second redirect through my_profile
            'profile' => $router->generate('player_profile', ['_locale' => 'cs', 'playerId' => PlayerFixture::PLAYER_REGULAR]),
        ];

        foreach ($expected as $tab => $destination) {
            $browser->request('GET', '/native/tab/' . $tab, server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']);
            self::assertResponseRedirects($destination, 302, $tab);
        }

        // A shell with the native top bar starts the Profile tab on the "You" page (Jan's "Variant C", 2026-12-05)
        $browser->request('GET', '/native/tab/profile', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US', 'HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseRedirects($router->generate('native_you', ['_locale' => 'cs']));
        $browser->request('GET', '/native/tab/profile', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state')]);
        self::assertResponseRedirects($router->generate('player_profile', ['_locale' => 'cs', 'playerId' => PlayerFixture::PLAYER_REGULAR]), 302, 'An older shell keeps the profile');
    }

    public function testTheYouPage(): void
    {
        $browser = self::createClient();
        $topBar = ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')];

        // A guest goes to the Profile tab's sign-in gate
        $browser->request('GET', '/native/de/you', server: $topBar);
        self::assertResponseRedirects('/native/de/anmelden/profile');

        // Apps only
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseStatusCodeSame(404);

        $crawler = $browser->request('GET', '/native/en/you', server: $topBar);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        // The tab's name (F9: "Me", the same word as the shells' tab label - NativeTitlesTest)
        self::assertSame('Me', trim($crawler->filter('title')->text()));
        // The player row opens the own profile itself (no my_profile redirect), Log out is here, not in the ☰ sheet
        $router = $browser->getContainer()->get(RouterInterface::class);
        $ownProfile = $router->generate('player_profile', ['_locale' => 'en', 'playerId' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertSame($ownProfile, $crawler->filter('[data-testid="native-you-player"]')->attr('href'));
        // The Me tab always shows this page: a re-tap opens nothing (Jan 2026-12-13, before: the own profile)
        self::assertCount(0, $crawler->filter('[data-native-tab-retap]'));
        self::assertCount(1, $crawler->filter('[data-testid="native-you-sign-out"]'));
        self::assertGreaterThan(5, $crawler->filter('[data-testid="native-you-account"] a')->count());
        // A tab root: the logo on the left of the top bar
        self::assertCount(1, $crawler->filter('[data-testid="native-nav-buttons"] [data-id="home"][data-style="logo"]'));

        // An ordinary page, never a modal: a tab's first screen cannot be one
        foreach (['ios', 'android'] as $platform) {
            $properties = $this->propertiesFor($this->pathConfiguration($browser, $platform), '/native/en/you');
            self::assertNotSame('modal', $properties['context'] ?? null, $platform);
            self::assertArrayNotHasKey('presentation', $properties, $platform);
        }
    }

    /**
     * The player card names the player once (Jan's F15): a named player gets "#CODE · Member" under the name, a player
     * without a name is shown as their #CODE (PlayerDisplayName) and the line below holds only the badges - none at all
     * for a non-member. The lines under it stand in groups with a heading each.
     */
    public function testTheYouPageNamesThePlayerOnce(): void
    {
        $browser = self::createClient();
        $topBar = ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')];

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/native/en/you', server: $topBar);
        self::assertSame('Sarah Williams', trim($crawler->filter('.native-menu-me-name')->text()));
        self::assertSame(['#PLAYER4', 'Member'], $crawler->filter('.native-menu-me-meta > span')->each(static fn ($span): string => trim($span->text())));
        self::assertSame(['Your puzzling', 'Your data', 'Account', 'Help'], $crawler->filter('[data-testid="native-you"] h2')->each(static fn ($heading): string => trim($heading->text())));

        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET name = NULL WHERE id IN (:stripe, :regular)',
            ['stripe' => PlayerFixture::PLAYER_WITH_STRIPE, 'regular' => PlayerFixture::PLAYER_REGULAR],
        );
        $crawler = $browser->request('GET', '/native/en/you', server: $topBar);
        self::assertSame('#PLAYER4', trim($crawler->filter('.native-menu-me-name')->text()));
        self::assertSame(['Member'], $crawler->filter('.native-menu-me-meta > span')->each(static fn ($span): string => trim($span->text())));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/native/en/you', server: $topBar);
        self::assertSame('#PLAYER1', trim($crawler->filter('.native-menu-me-name')->text()));
        self::assertCount(0, $crawler->filter('.native-menu-me-meta'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testTheWelcomePageForGuests(string $locale): void
    {
        $browser = self::createClient();
        $url = $browser->getContainer()->get(RouterInterface::class)->generate('native_welcome', ['_locale' => $locale]);
        self::assertStringStartsWith('/native/', $url);

        $crawler = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, nofollow"]'));
        // Back via /native/after-sign-in to /refresh_historical_location: the modal closes and the tab reloads into the hub
        self::assertCount(1, $crawler->filter('a[data-testid="native-welcome-sign-in"][href="/login?return=/native/after-sign-in"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-welcome-register"][href="/register?return=/native/after-sign-in"]'));
        self::assertCount(1, $crawler->filter('[data-controller="native-auth-gate"]'));
        self::assertSame(
            $browser->getContainer()->get(RouterInterface::class)->generate('puzzles', ['_locale' => $locale]),
            $crawler->filter('a[data-testid="native-welcome-browse"]')->attr('href'),
        );
        self::assertStringNotContainsString('native_app.', (string) $browser->getResponse()->getContent(), 'every text translated');
    }

    /**
     * "Browse puzzles without an account" switches to the Puzzles tab in a shell with `tab-links` (it gets the tab's
     * start URL - Known issue #11); older shells keep the list's own URL and push it in Home as before
     */
    public function testBrowsingPuzzlesFromTheWelcomePageGoesToThePuzzlesTab(): void
    {
        $browser = self::createClient();

        foreach ([NativeChromeTest::ios('auth-state', 'tab-links'), NativeChromeTest::android('auth-state', 'tab-links')] as $userAgent) {
            $crawler = $browser->request('GET', '/native/en/welcome', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertSame('/native/tab/puzzles', $crawler->filter('a[data-testid="native-welcome-browse"]')->attr('href'), $userAgent);
        }

        foreach ([NativeChromeTest::ios('auth-state'), NativeChromeTest::android('auth-state')] as $userAgent) {
            $crawler = $browser->request('GET', '/native/en/welcome', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertSame('/en/puzzle', $crawler->filter('a[data-testid="native-welcome-browse"]')->attr('href'), $userAgent);
        }
    }

    public function testASignedInPlayerSkipsTheWelcomePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/native/en/welcome');

        self::assertResponseRedirects('/en/hub');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function localesAndGatedTabs(): iterable
    {
        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            foreach (NativeSignInGateController::TABS as $tab) {
                yield "{$locale} {$tab}" => [$locale, $tab];
            }
        }
    }

    #[DataProvider('localesAndGatedTabs')]
    public function testTheSignInGateOfAGuestTab(string $locale, string $tab): void
    {
        $browser = self::createClient();
        $url = $browser->getContainer()->get(RouterInterface::class)->generate('native_sign_in_gate', ['_locale' => $locale, 'tab' => $tab]);
        self::assertStringStartsWith('/native/', $url);

        $crawler = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertCount(1, $crawler->filter('[data-testid="native-sign-in-gate"][data-controller="native-auth-gate"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-gate-sign-in"][href="/login?return=/native/after-sign-in"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-gate-register"][href="/register?return=/native/after-sign-in"]'));
        self::assertStringNotContainsString('native_app.', (string) $response->getContent(), 'every text translated');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nativeLocales(): iterable
    {
        foreach (NativeTabController::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('nativeLocales')]
    public function testTheSignInToContinuePageOfAGuest(string $locale): void
    {
        $browser = self::createClient();
        $url = $browser->getContainer()->get(RouterInterface::class)->generate('native_sign_in_required', ['_locale' => $locale, 'return' => '/en/edit-profile']);
        self::assertStringStartsWith('/native/', $url);

        $crawler = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertCount(1, $crawler->filter('[data-testid="native-sign-in-required"][data-controller="native-auth-gate"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-gate-sign-in"][href="/login?return=/native/after-sign-in"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-gate-register"][href="/register?return=/native/after-sign-in"]'));
        self::assertStringNotContainsString('native_app.', (string) $response->getContent(), 'every text translated');
    }

    public function testTheSignInToContinuePageSendsASignedInPlayerOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $browser->request('GET', '/native/en/sign-in-required?return=/en/edit-profile');
        self::assertResponseRedirects('/en/edit-profile');

        $browser->request('GET', '/native/en/sign-in-required?return=' . rawurlencode('/en/edit-profile?tab=privacy'));
        self::assertResponseRedirects('/en/edit-profile?tab=privacy');

        foreach (['', '//evil.example', 'https://evil.example/x'] as $return) {
            $browser->request('GET', '/native/en/sign-in-required?return=' . rawurlencode($return));
            self::assertResponseRedirects($router->generate('native_tab', ['tab' => 'home']));
        }
    }

    /**
     * Opened from the You page, saving the profile pushed the profile over the form (Back showed the stale form): in
     * the apps the forms replace themselves by their result. The web keeps its markup.
     */
    public function testTheEditProfileFormReplacesItselfInTheApps(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $app = $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseIsSuccessful();
        $forms = $app->filter('form[name]');
        self::assertGreaterThanOrEqual(1, $forms->count());
        self::assertCount($forms->count(), $app->filter('form[name][data-turbo-action="replace"]'));

        $web = $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $web->filter('form[data-turbo-action]'));
    }

    public function testASignedInPlayerPassesTheGateInOneRedirect(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $browser->request('GET', '/native/en/sign-in/add');
        self::assertResponseRedirects($router->generate('puzzle_add', ['_locale' => 'en']));

        $browser->request('GET', '/native/en/sign-in/profile');
        self::assertResponseRedirects($router->generate('player_profile', ['_locale' => 'en', 'playerId' => PlayerFixture::PLAYER_REGULAR]));

        // A shell with the native top bar: the Profile tab's root is the "You" page
        $browser->request('GET', '/native/en/sign-in/profile', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseRedirects($router->generate('native_you', ['_locale' => 'en']));

        $browser->request('GET', '/native/en/sign-in/settings');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheHistoricalLocationsAreBlankPagesForTheApps(): void
    {
        $browser = self::createClient();

        foreach ([NativeHistoricalLocationController::RECEDE, NativeHistoricalLocationController::RESUME, NativeHistoricalLocationController::REFRESH] as $path) {
            // Hotwire Native acts on these URLs itself; a form submission reaches it only through a 200 answer
            $browser->request('GET', $path, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('no-store'), $path);
            self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'), $path);

            // A browser has nothing to do there
            $browser->request('GET', $path);
            self::assertResponseRedirects('/', 302, $path);
        }

        // The sign-in return URL hops to the refresh - in the apps only, at the end of a Turbo form submission
        $browser->request('GET', NativeHistoricalLocationController::AFTER_SIGN_IN, server: [
            'HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android'],
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);
        self::assertResponseRedirects(NativeHistoricalLocationController::REFRESH, 302);
        $browser->request('GET', NativeHistoricalLocationController::AFTER_SIGN_IN);
        self::assertResponseRedirects('/', 302);
        self::assertNotNull(ReturnUrl::tryFrom(NativeHistoricalLocationController::AFTER_SIGN_IN));

        // Never the historical URL itself in a link: both shells match their rules against the whole URL, query included
        $configuration = $this->pathConfiguration($browser, 'android');
        foreach (['/native/en/sign-in/add', '/native/en/welcome'] as $page) {
            $html = (string) $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']])->html();
            self::assertStringNotContainsString('_historical_location', $html, $page);
        }
        self::assertSame('modal', $this->propertiesFor($configuration, '/login?return=/native/after-sign-in')['context']);
    }

    /**
     * RC walk 2026-12-03: Hotwire Android refreshed a screen whose own URL was /native/after-sign-in - each reload
     * answered "refresh" again, ~20 requests a second. Loaded as a page (a WebView navigation or a Turbo visit), the
     * path goes to the Profile tab's start, and nothing on that way leads back.
     */
    public function testAfterSignInLoadedAsAPageNeverLoops(): void
    {
        $loads = [
            'WebView navigation' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Turbo visit' => 'text/html, application/xhtml+xml',
        ];

        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $player) {
                foreach ($loads as $load => $accept) {
                    self::ensureKernelShutdown();
                    $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent, 'HTTP_ACCEPT' => $accept]);
                    $message = sprintf('%s, %s, %s', $platform, $player ?? 'guest', $load);

                    if ($player !== null) {
                        TestingLogin::asPlayer($browser, $player);
                    }

                    $browser->request('GET', NativeHistoricalLocationController::AFTER_SIGN_IN);
                    self::assertResponseRedirects('/native/tab/profile', 302, $message);

                    for ($hop = 0; $hop < 5 && $browser->getResponse()->isRedirect(); $hop++) {
                        $browser->followRedirect();
                        $path = $browser->getRequest()->getPathInfo();
                        self::assertStringNotContainsString('historical_location', $path, $message);
                        self::assertNotSame(NativeHistoricalLocationController::AFTER_SIGN_IN, $path, $message);
                    }

                    self::assertResponseIsSuccessful($message);
                    self::assertSame(
                        $player === null ? '/native/en/sign-in/profile' : '/en/player-profile/' . $player,
                        $browser->getRequest()->getPathInfo(),
                        $message,
                    );
                }
            }
        }
    }

    public function testSigningInFromAGateComesBackToTheRefreshLocation(): void
    {
        $browser = self::createClient();
        // Randomized: the login rate limiter's cache survives across tests and runs
        $email = sprintf('native.gate+%s@example.com', bin2hex(random_bytes(4)));
        $userAccount = new UserAccount(Uuid::uuid7(), 'native|' . bin2hex(random_bytes(4)), $email, TestClock::now());
        $userAccount->applyAuth0Import($email, password_hash('native-gate-test', PASSWORD_BCRYPT, ['cost' => 4]), true, TestClock::now());
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->flush();

        $crawler = $browser->request('GET', '/login?return=' . NativeHistoricalLocationController::AFTER_SIGN_IN, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);
        $form = $crawler->filter('#login-form')->form([
            'email' => $email,
            'password' => 'native-gate-test',
        ]);
        $browser->submit($form, serverParameters: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);

        self::assertResponseRedirects(NativeHistoricalLocationController::AFTER_SIGN_IN);
    }

    public function testSigningOutInTheAppsStartsTheTabOverOnTheWelcomePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/logout', server: [
            'HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS'],
            'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9',
        ]);
        self::assertResponseRedirects('/native/de/abgemeldet');

        $crawler = $browser->request('GET', '/native/de/abgemeldet', server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="native-welcome"]'));

        // The path configuration makes it the tab's new root
        $configuration = $this->pathConfiguration($browser, 'ios');
        self::assertSame('replace_root', $this->propertiesFor($configuration, '/native/de/abgemeldet')['presentation']);
        // iOS: without an animation - overlapping animated root swaps blanked Home after a sign-out from the menu sheet
        self::assertFalse($this->propertiesFor($configuration, '/native/de/abgemeldet')['animated'] ?? null);
        self::assertArrayNotHasKey('animated', $this->propertiesFor($configuration, '/native/de/willkommen'));
        self::assertArrayNotHasKey('animated', $this->propertiesFor($this->pathConfiguration($browser, 'android'), '/native/de/abgemeldet'));
        self::assertArrayNotHasKey('presentation', $this->propertiesFor($configuration, '/native/de/willkommen'));

        // The web keeps its own target
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/logout');
        self::assertResponseRedirects('/');
    }

    /**
     * The tap on "Puzzlers I follow" starts Home over - pushed, it was a second Home with a Back button. Only that
     * widget: the community's and "My puzzling" open a page over their tab.
     */
    public function testTheFollowingWidgetsTapStartsHomeOver(): void
    {
        $browser = self::createClient();

        foreach (['ios', 'android'] as $platform) {
            $configuration = $this->pathConfiguration($browser, $platform);
            self::assertSame('replace_root', $this->propertiesFor($configuration, '/native/widget/open?show=following')['presentation'] ?? null, $platform);

            foreach (['', '?show=me', '?show=me&period=month', '?show=followingx'] as $query) {
                self::assertArrayNotHasKey('presentation', $this->propertiesFor($configuration, '/native/widget/open' . $query), $platform . ' ' . $query);
            }
        }
    }

    /**
     * Where the e-mailed sign-in link lands in the Android app (Known issue #8, LoginLinkSuccessHandler): the Me tab's
     * start under its own name, a fresh root in Android's path configuration only - iOS moves any other `replace_root`
     * to Home (the sign-out landing), so it must never see one here.
     */
    public function testTheAndroidSignInLinkLandingStartsTheMeTabOver(): void
    {
        $browser = self::createClient();

        $android = $this->propertiesFor($this->pathConfiguration($browser, 'android'), NativeTabController::SIGNED_IN);
        self::assertSame('replace_root', $android['presentation'] ?? null);
        self::assertArrayNotHasKey('presentation', $this->propertiesFor($this->pathConfiguration($browser, 'ios'), NativeTabController::SIGNED_IN));
        // Only that path: not the tab start URLs, not a page under it
        self::assertArrayNotHasKey('presentation', $this->propertiesFor($this->pathConfiguration($browser, 'android'), '/native/tab/profile'));
        self::assertArrayNotHasKey('presentation', $this->propertiesFor($this->pathConfiguration($browser, 'android'), NativeTabController::SIGNED_IN . '/x'));

        // It is the Profile tab's start: the gate for a guest, the real page in one redirect for a player
        $browser->request('GET', NativeTabController::SIGNED_IN, server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US', 'HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);
        self::assertResponseRedirects('/native/en/sign-in/profile');
    }

    /**
     * Hotwire Native merges the properties of every matching rule, later rules winning
     *
     * @param array{settings: array<string, mixed>, rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration
     * @return array<string, mixed>
     */
    private function propertiesFor(array $configuration, string $url): array
    {
        $properties = [];

        foreach ($configuration['rules'] as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                if (preg_match('#' . str_replace('#', '\#', $pattern) . '#u', $url) === 1) {
                    $properties = array_merge($properties, $rule['properties']);
                    break;
                }
            }
        }

        return $properties;
    }
}
