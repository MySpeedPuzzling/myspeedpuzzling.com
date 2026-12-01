<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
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

        // Same rules apart from the Android destinations
        self::assertSame(array_column($ios['rules'], 'patterns'), array_column($android['rules'], 'patterns'));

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

        foreach (['/en/hub', '/', '/en/puzzle', '/login-link-x', '/login/social/google', '/en/membership', '/welcome'] as $url) {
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
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function guestTabs(): iterable
    {
        yield 'home' => ['home', '/native/de/willkommen'];
        yield 'puzzles' => ['puzzles', '/de/puzzle'];
        yield 'add' => ['add', '/login?return=/de/puzzle-hinzufuegen'];
        yield 'community' => ['community', '/de/puzzler'];
        yield 'profile' => ['profile', '/login?return=/de/mein-profil'];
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
        self::assertCount(1, $crawler->filter('a[data-testid="native-welcome-sign-in"][href="/login"]'));
        self::assertCount(1, $crawler->filter('a[data-testid="native-welcome-register"][href="/register"]'));
        self::assertSame(
            $browser->getContainer()->get(RouterInterface::class)->generate('puzzles', ['_locale' => $locale]),
            $crawler->filter('a[data-testid="native-welcome-browse"]')->attr('href'),
        );
        self::assertStringNotContainsString('native_app.', (string) $browser->getResponse()->getContent(), 'every text translated');
    }

    public function testASignedInPlayerSkipsTheWelcomePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/native/en/welcome');

        self::assertResponseRedirects('/en/hub');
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
