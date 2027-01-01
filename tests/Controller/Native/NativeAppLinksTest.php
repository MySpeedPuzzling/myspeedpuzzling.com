<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\Controller\Native\AndroidAssetLinksController;
use SpeedPuzzling\Web\Controller\Native\AppleAppSiteAssociationController;
use SpeedPuzzling\Web\Controller\Native\NativeShortcutController;
use SpeedPuzzling\Web\Services\Native\NativeAppLinks;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use SpeedPuzzling\Web\Value\PasswordResetToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Links that open the apps (docs/features/mobile-apps/links-and-quick-actions.md): the two association files, and the
 * guarantee that no purchase page - every `#[NotInNativeApp]` route, vouchers, the membership page - nor any route
 * outside the reviewed allow-list (NativeAppLinks::ROUTES) can ever open in an app (V1-PLAN.md WP16, store review D5).
 */
final class NativeAppLinksTest extends WebTestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string SAMPLE_CODE = 'simonka';

    private const string SAMPLE_ID = '018f0d2c-6a4e-7b3c-9d2e-1f2a3b4c5d6e';

    /** The shape of an e-mailed password reset token (PasswordResetToken: 64 lower-case hex characters) */
    private const string SAMPLE_TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** The shape of a shared stopwatch's code (32 lower-case hex characters) */
    private const string SAMPLE_STOPWATCH_CODE = '0123456789abcdef0123456789abcdef';

    /** Never in the apps by link, whatever the attribute says (pages that offer or explain buying) */
    private const array ALWAYS_EXCLUDED = ['membership', 'claim_voucher'];

    public function testTheAppleAppSiteAssociation(): void
    {
        $browser = self::createClient();
        /** @var array{applinks: array{details: list<array{appIDs: list<string>, components: list<array<string, string>>}>}, webcredentials: array{apps: list<string>}} $association */
        $association = $this->fetchJson($browser, '/.well-known/apple-app-site-association');

        self::assertSame([AppleAppSiteAssociationController::APP_ID], $association['applinks']['details'][0]['appIDs']);
        self::assertSame([AppleAppSiteAssociationController::APP_ID], $association['webcredentials']['apps'], 'The https callback of the social sign-in needs the web credentials association');

        $components = $association['applinks']['details'][0]['components'];
        self::assertContains(['/' => '/en/puzzle/????????-????-????-????-????????????', 'comment' => 'puzzle_detail'], $components);
        self::assertContains(['/' => '/login-link/check', 'comment' => 'sign_in_link_check'], $components);
        // The Home tab: the App Store's in-app event "Puzzled 2026" links there (AppHomeLinkController)
        self::assertContains(['/' => '/app/home', 'comment' => 'app_home_link'], $components);
        // "Your registration" of the registration e-mails, in every language
        foreach (['/moje-registrace', '/en/my-registration', '/es/my-registration', '/ja/my-registration', '/fr/my-registration', '/de/my-registration'] as $path) {
            self::assertContains(['/' => $path . '/????????-????-????-????-????????????', 'comment' => 'my_registration'], $components);
        }
        // The other e-mailed links of an account (TestFlight 1191: the confirmation link opened Safari) - the reset
        // token exactly, so /password-reset/sent and the request form stay in the browser
        self::assertContains(['/' => '/verify-email', 'comment' => 'verify_email'], $components);
        self::assertContains(['/' => '/password-reset/' . str_repeat('?', PasswordResetToken::LENGTH), 'comment' => 'password_reset'], $components);
        // The account deletion link (App Store 5.1.1(v): deleting the account without leaving the app)
        self::assertContains(['/' => '/delete-account/' . str_repeat('?', AccountDeletionToken::LENGTH), 'comment' => 'confirm_account_deletion'], $components);
        // A shared stopwatch's QR code
        self::assertContains(['/' => '/s/' . str_repeat('?', 32), 'comment' => 'stopwatch_join'], $components);
        // The Japanese paths both as text and percent-encoded
        self::assertContains(['/' => '/ja/パズル/????????-????-????-????-????????????', 'comment' => 'puzzle_detail'], $components);
        self::assertContains(['/' => '/ja/' . rawurlencode('パズル') . '/????????-????-????-????-????????????', 'comment' => 'puzzle_detail'], $components);
    }

    public function testTheAndroidAssetLinks(): void
    {
        $browser = self::createClient();
        /** @var list<array{relation: list<string>, target: array{namespace: string, package_name: string, sha256_cert_fingerprints: list<string>}}> $links */
        $links = $this->fetchJson($browser, '/.well-known/assetlinks.json');

        self::assertCount(1, $links);
        // App Links + Auth Tab, and saved passwords shared between the site and the app (night 2026-12-04, R2-16)
        self::assertSame(['delegate_permission/common.handle_all_urls', 'delegate_permission/common.get_login_creds'], $links[0]['relation']);
        self::assertSame('android_app', $links[0]['target']['namespace']);
        self::assertSame(AndroidAssetLinksController::PACKAGE_NAME, $links[0]['target']['package_name']);
        self::assertNotEmpty($links[0]['target']['sha256_cert_fingerprints']);
    }

    public function testFingerprintsFromConfigurationAreValidatedAndNormalised(): void
    {
        $upload = implode(':', array_fill(0, 32, 'ab'));
        $play = implode(':', array_fill(0, 32, '0F'));

        self::assertSame(
            [strtoupper($upload), $play],
            AndroidAssetLinksController::fingerprints(" {$upload} , {$play},{$play}, not-a-fingerprint, AB:CD"),
        );
        self::assertSame([], AndroidAssetLinksController::fingerprints(''));
    }

    /**
     * Walks the whole router: a route whose path - ids filled in, as text and percent-encoded - matches an iOS
     * component or an Android path pattern must be on the allow-list. Purchase routes are checked by name on top.
     */
    public function testOnlyTheAllowListOpensTheAppsAndNeverAPurchasePage(): void
    {
        self::bootKernel();
        $appLinks = self::getContainer()->get(NativeAppLinks::class);
        $router = self::getContainer()->get(RouterInterface::class);

        $iosRegexes = array_map(
            static fn (array $component): string => self::globToRegex($component['/']),
            $appLinks->appleComponents(),
        );
        $androidRegexes = array_map(self::androidPatternToRegex(...), $appLinks->androidPathPatterns());

        $attributeRoutes = [];
        $unexpected = [];
        $matchedAllowed = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (self::isNotInNativeApp($route)) {
                $attributeRoutes[] = $canonical;
            }

            // A link only ever opens a page: what a form sends may share its address (joining a stopwatch by its code)
            if ($route->getMethods() !== [] && in_array('GET', $route->getMethods(), true) === false) {
                continue;
            }

            // Every parameter filled with an id, with a token, with a player's code: any shape may be what a link pattern takes
            foreach ([self::SAMPLE_ID, self::SAMPLE_TOKEN, self::SAMPLE_STOPWATCH_CODE, self::SAMPLE_CODE] as $value) {
                $sample = (string) preg_replace('/\{[^}]+\}/', $value, $route->getPath());
                $encoded = implode('/', array_map(
                    static fn (string $segment): string => $segment === $value ? $segment : rawurlencode($segment),
                    explode('/', $sample),
                ));

                foreach ([...$iosRegexes, ...$androidRegexes] as $regex) {
                    if (preg_match($regex, $sample) === 1 || preg_match($regex, $encoded) === 1) {
                        if (array_key_exists($canonical, NativeAppLinks::ROUTES)) {
                            $matchedAllowed[$canonical] = true;
                        } else {
                            $unexpected[] = "{$name} {$route->getPath()}";
                        }
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($unexpected)), 'These routes would open in the apps but are not on NativeAppLinks::ROUTES');
        self::assertEqualsCanonicalizing(array_keys(NativeAppLinks::ROUTES), array_keys($matchedAllowed), 'Every allowed route is reachable by a link');

        // The names added by hand must exist, or a rename would leave the guard blind
        foreach (self::ALWAYS_EXCLUDED as $routeName) {
            self::assertNotNull(
                $router->getRouteCollection()->get($routeName) ?? $router->getRouteCollection()->get($routeName . '.en'),
                "Route {$routeName} no longer exists - update ALWAYS_EXCLUDED",
            );
        }

        // The exclusions come from the attribute itself, so a new purchase controller is covered without a list here
        // (each of these can fail: the list starts empty and is filled from the attribute only)
        self::assertContains('buy_membership', $attributeRoutes);
        self::assertContains('start_free_trial', $attributeRoutes);
        self::assertContains('claim_voucher', $attributeRoutes);
        $purchaseRoutes = array_unique([...self::ALWAYS_EXCLUDED, ...$attributeRoutes]);
        self::assertSame([], array_values(array_intersect($purchaseRoutes, array_keys(NativeAppLinks::ROUTES))));
    }

    /**
     * Android compiles its match list into the binary: the manifest's App Links filter must carry exactly the server's
     * list. After a deliberate change, copy NativeAppLinks::androidPathPatterns() into the manifest.
     */
    public function testTheAndroidManifestCarriesExactlyTheServersList(): void
    {
        self::bootKernel();
        $appLinks = self::getContainer()->get(NativeAppLinks::class);

        $manifest = new \DOMDocument();
        $manifest->load(self::ROOT . '/android/app/src/main/AndroidManifest.xml');
        $xpath = new \DOMXPath($manifest);
        $xpath->registerNamespace('android', 'http://schemas.android.com/apk/res/android');

        $filters = $xpath->query('//intent-filter[@android:autoVerify="true"]');
        self::assertNotFalse($filters);
        self::assertCount(1, $filters, 'One App Links filter');
        $filter = $filters->item(0);
        self::assertInstanceOf(\DOMElement::class, $filter);

        $values = static function (string $attribute) use ($xpath, $filter): array {
            $nodes = $xpath->query('data/@android:' . $attribute, $filter);
            self::assertNotFalse($nodes);

            return array_map(static fn (\DOMNode|\DOMNameSpaceNode $node): string => (string) $node->nodeValue, iterator_to_array($nodes));
        };

        self::assertSame(['https'], $values('scheme'));
        self::assertSame(['${linkHost}'], $values('host'));
        self::assertSame([], $values('pathPrefix'), 'A prefix would open every page below it');

        $manifestPaths = [...$values('pathPattern'), ...$values('path')];
        $serverPaths = array_map(
            static fn (string $pattern): string => $pattern,
            $appLinks->androidPathPatterns(),
        );

        self::assertEqualsCanonicalizing($serverPaths, $manifestPaths);
    }

    public function testThePathConfigurationNamesTheTabOfEachLinkAndQuickAction(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/path-configuration/ios_v1.json');
        self::assertResponseIsSuccessful();
        /** @var array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
        $configuration = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $tabOf = static function (string $url) use ($configuration): null|string {
            $tab = null;

            foreach ($configuration['rules'] as $rule) {
                foreach ($rule['patterns'] as $pattern) {
                    if (preg_match('#' . str_replace('#', '\#', $pattern) . '#u', $url) === 1 && isset($rule['properties']['tab'])) {
                        $tab = $rule['properties']['tab'];
                    }
                }
            }

            return is_string($tab) ? $tab : null;
        };

        self::assertSame('puzzles', $tabOf('/en/puzzle/' . self::SAMPLE_ID));
        self::assertSame('puzzles', $tabOf('/krabice/' . self::SAMPLE_ID));
        self::assertSame('community', $tabOf('/en/player-results/' . self::SAMPLE_ID . '?pieces=500'));
        self::assertSame('home', $tabOf('/app/home'));
        self::assertSame('home', $tabOf('/en/my-registration/' . self::SAMPLE_ID));
        self::assertSame('home', $tabOf('/moje-registrace/' . self::SAMPLE_ID));
        self::assertNull($tabOf('/en/registration/' . self::SAMPLE_TOKEN), 'The personal link is a secret: the browser');
        self::assertSame('puzzles', $tabOf('/vysledek/' . self::SAMPLE_ID . '?return=/en/hub'));
        self::assertSame('community', $tabOf('/ja/プレイヤー-プロフィール/' . self::SAMPLE_ID));
        self::assertSame('community', $tabOf('/ja/' . rawurlencode('プレイヤー-プロフィール') . '/' . self::SAMPLE_ID));
        self::assertSame('community', $tabOf('/@' . self::SAMPLE_CODE));
        self::assertNull($tabOf('/' . self::SAMPLE_CODE));
        self::assertSame('profile', $tabOf('/login-link/check?user=a&expires=1&hash=b'));
        self::assertSame('profile', $tabOf('/verify-email?token=abc.def'));
        self::assertSame('profile', $tabOf('/password-reset/' . self::SAMPLE_TOKEN));
        self::assertNull($tabOf('/password-reset/sent'));
        self::assertNull($tabOf('/password-reset'));
        self::assertNull($tabOf('/password-reset/' . self::SAMPLE_ID));
        self::assertSame('profile', $tabOf('/delete-account/' . self::SAMPLE_TOKEN));
        self::assertNull($tabOf('/delete-account/' . self::SAMPLE_ID));
        self::assertNull($tabOf('/account-deleted'));
        self::assertSame('add', $tabOf('/s/' . self::SAMPLE_STOPWATCH_CODE));
        self::assertNull($tabOf('/s/' . self::SAMPLE_TOKEN));
        self::assertSame('add', $tabOf('/native/shortcut/add'));
        self::assertSame('add', $tabOf('/native/shortcut/stopwatch'));
        self::assertSame('puzzles', $tabOf('/native/shortcut/scan'));
        self::assertSame('puzzles', $tabOf('/native/shortcut/search'));
        self::assertNull($tabOf('/en/puzzle'));
        self::assertNull($tabOf('/en/puzzle/' . self::SAMPLE_ID . '/qr-code'));
    }

    /**
     * A quick action is an ordinary page in its tab: the rule of the search screen also caught
     * `/native/shortcut/search`, so "Search puzzles" opened the puzzles in a full-screen window without the tab bar
     * (found 2026-12-16).
     */
    #[DataProvider('platforms')]
    public function testEveryQuickActionOpensAsAnOrdinaryPageInItsTab(string $platform): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/path-configuration/' . $platform . '_v1.json');
        self::assertResponseIsSuccessful();
        /** @var array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
        $configuration = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $propertiesOf = static function (string $url) use ($configuration): array {
            $properties = [];

            foreach ($configuration['rules'] as $rule) {
                foreach ($rule['patterns'] as $pattern) {
                    if (preg_match('#' . str_replace('#', '\#', $pattern) . '#u', $url) === 1) {
                        $properties = [...$properties, ...$rule['properties']];
                    }
                }
            }

            return $properties;
        };

        $ordinaryPage = $propertiesOf('/en/puzzle');

        foreach (NativeShortcutController::TABS as $shortcut => $tab) {
            self::assertEquals(
                [...$ordinaryPage, 'link_menu' => false, 'tab' => $tab],
                $propertiesOf('/native/shortcut/' . $shortcut),
                $shortcut,
            );
        }

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            self::assertSame('modal', $propertiesOf('/native/' . $locale . '/search?type=players')['context'] ?? null, $locale);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function platforms(): iterable
    {
        yield 'ios' => ['ios'];
        yield 'android' => ['android'];
    }

    /**
     * @return array<mixed>
     */
    private function fetchJson(KernelBrowser $browser, string $path): array
    {
        $browser->request('GET', $path);
        self::assertResponseStatusCodeSame(200, 'Apple and Google follow no redirect');

        $response = $browser->getResponse();
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
        self::assertSame([], $response->headers->getCookies(), 'Same for everybody: no cookie');

        $decoded = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $browser->request('HEAD', $path);
        self::assertResponseStatusCodeSame(200);

        return $decoded;
    }

    private static function isNotInNativeApp(Route $route): bool
    {
        $controller = $route->getDefault('_controller');

        if (!is_string($controller)) {
            return false;
        }

        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];

        if (!class_exists($class)) {
            return false;
        }

        $reflection = new \ReflectionClass($class);

        if ($reflection->getAttributes(NotInNativeApp::class) !== []) {
            return true;
        }

        return $reflection->hasMethod($method) && $reflection->getMethod($method)->getAttributes(NotInNativeApp::class) !== [];
    }

    /** AASA: `*` any characters, `?` exactly one, the whole path */
    private static function globToRegex(string $glob): string
    {
        $regex = '';

        foreach (preg_split('//u', $glob, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $regex .= match ($char) {
                '*' => '.*',
                '?' => '.',
                default => preg_quote($char, '#'),
            };
        }

        return '#^' . $regex . '$#u';
    }

    /** Android pathPattern: `.` any character, `.*` any characters, the whole path */
    private static function androidPatternToRegex(string $pattern): string
    {
        $regex = '';

        foreach (preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $regex .= match ($char) {
                '.' => '.',
                '*' => '*',
                default => preg_quote($char, '#'),
            };
        }

        return '#^' . $regex . '$#u';
    }
}
