<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Puzzled 2026 ships dark (docs/features/feature_flags.md "PUZZLED_2026"): while the flag is off every surface answers
 * 404 to everybody but an admin - a guest too, never a sign-in redirect, never a 403 - and the 404 carries no hint of
 * the feature. PuzzledFeature is the single decision point; this test asks every `puzzled_*` route, read from the
 * router, so a new route cannot be missed: it fails until the route has its entry in ROUTES.
 */
final class PuzzledGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string ANONYMOUS = 'anonymous';
    private const string PLAYER = 'player';
    private const string ADMIN = 'admin';

    /** Expected answer: a redirect to the sign-in page (LoginEntryPoint), coming back to the URL asked */
    private const string SIGN_IN = 'sign-in';

    /** The signed-in viewers: fixture players of .claude/fixtures.md */
    private const array VIEWERS = [
        self::ANONYMOUS => null,
        self::PLAYER => PlayerFixture::PLAYER_REGULAR,
        self::ADMIN => PlayerFixture::PLAYER_ADMIN,
    ];

    /**
     * Every `puzzled_*` route (canonical name) => its requests, each: the HTTP method, the route's parameters and the
     * query (name the fixture player whose page or card it asks for), optionally `by_viewer` - per viewer, parameters,
     * query and POST body merged over the shared ones (a viewer's own card version, a form's fields) - and the expected
     * answer per flag state (`off` / `on`) and viewer: an HTTP status or SIGN_IN. While dark (`off`) only an admin
     * passes: 200, or 303 for a POST. The card routes (M3) and the public page + its toggle (M4) are added here with
     * their controllers.
     *
     * @var array<string, array<string, array{method: string, parameters: array<string, string>, query: array<string, string>, by_viewer?: array<string, array{parameters?: array<string, string>, query?: array<string, string>, body?: array<string, string>}>, off: array<string, int|string>, on: array<string, int|string>}>>
     */
    private const array ROUTES = [
        'puzzled_story' => [
            'own story' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'off' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
                'on' => [self::ANONYMOUS => self::SIGN_IN, self::PLAYER => 200, self::ADMIN => 200],
            ],
            // The admin's read-only preview; the code in capitals - looked up case-insensitively
            'admin preview of another player' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => ['as' => 'PLAYER1'],
                'off' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
                'on' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
            ],
            'admin preview of an unknown code' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => ['as' => 'nobody-has-this-code'],
                'off' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
                'on' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
        ],
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEveryPuzzledRouteHasItsGateCases(): void
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (str_starts_with($canonical, 'puzzled_')) {
                $routes[$canonical] = true;

                continue;
            }

            // A Puzzled surface named otherwise would slip past the gate cases - every route under /puzzled/ must be one
            self::assertStringNotContainsString(
                '/puzzled/',
                $route->getPath(),
                "The route {$canonical} serves a Puzzled 2026 path but is not named puzzled_* - rename it so PuzzledGateTest covers it.",
            );
        }

        self::assertNotSame([], $routes, 'No puzzled_* route found - did the route names change?');

        foreach (array_keys($routes) as $name) {
            self::assertArrayHasKey(
                $name,
                self::ROUTES,
                "The route {$name} has no gate case. Add it to PuzzledGateTest::ROUTES (method, parameters, the expected status per viewer with the flag off and on) - every Puzzled 2026 surface must 404 for everybody but admins while the feature is dark.",
            );
        }

        foreach (array_keys(self::ROUTES) as $name) {
            self::assertArrayHasKey($name, $routes, "PuzzledGateTest::ROUTES lists {$name}, which is not a route (renamed or removed?)");
        }
    }

    /**
     * @return iterable<string, array{string, string, bool, string}>
     */
    public static function gateCases(): iterable
    {
        foreach (self::ROUTES as $route => $cases) {
            foreach (array_keys($cases) as $case) {
                foreach ([false, true] as $flag) {
                    foreach (array_keys(self::VIEWERS) as $viewer) {
                        yield sprintf('%s, %s, flag %s, %s', $route, $case, $flag ? 'on' : 'off', $viewer) => [$route, $case, $flag, $viewer];
                    }
                }
            }
        }
    }

    #[DataProvider('gateCases')]
    public function testTheGate(string $route, string $case, bool $flag, string $viewer): void
    {
        $request = self::request($route, $case);
        $expected = $request[$flag ? 'on' : 'off'][$viewer];

        $this->overrideFeatureFlagEnv('PUZZLED_2026', $flag);
        // Not in debug: a 404 is the real error page, not the exception page naming the controller
        $browser = self::createClient(['debug' => false]);

        $player = self::VIEWERS[$viewer];
        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        $own = $request['by_viewer'][$viewer] ?? [];
        $parameters = ($own['parameters'] ?? []) + $request['parameters'];
        $query = ($own['query'] ?? []) + $request['query'];

        $url = $browser->getContainer()->get(RouterInterface::class)->generate($route, $parameters + $query);
        $browser->request($request['method'], $url, $own['body'] ?? []);
        $response = $browser->getResponse();
        $body = (string) $response->getContent();

        if ($expected === self::SIGN_IN) {
            self::assertSame(302, $response->getStatusCode(), $url);
            $location = (string) $response->headers->get('Location');
            self::assertSame('/login', parse_url($location, PHP_URL_PATH), $url);
            parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
            self::assertSame($url, $query['return'] ?? null, $url);

            return;
        }

        self::assertSame($expected, $response->getStatusCode(), $url);

        // While dark nobody but an admin may learn the feature exists - nor may a guest, ever, from a refused URL
        if ($expected === 404 && $viewer !== self::ADMIN && ($flag === false || $viewer === self::ANONYMOUS)) {
            self::assertStringNotContainsString('Puzzled', $body, "{$url}: the 404 hints at the feature");
        }

        if ($expected === 200) {
            self::assertSame('noindex', $response->headers->get('X-Robots-Tag'), $url);
            self::assertTrue($response->headers->hasCacheControlDirective('private'), $url);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'), $url);
        }
    }

    /**
     * One request of ROUTES, typed as the map allows (the constant's literal type has no optional keys)
     *
     * @return array{method: string, parameters: array<string, string>, query: array<string, string>, by_viewer?: array<string, array{parameters?: array<string, string>, query?: array<string, string>, body?: array<string, string>}>, off: array<string, int|string>, on: array<string, int|string>}
     */
    private static function request(string $route, string $case): array
    {
        return self::ROUTES[$route][$case];
    }

    public function testTheAdminPreviewNamesThePlayerAndOwnStoryHasNoBar(): void
    {
        $this->overrideFeatureFlagEnv('PUZZLED_2026', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/puzzled/2026?as=player1');
        self::assertResponseIsSuccessful();
        $bar = $crawler->filter('[data-testid="puzzled-admin-preview"]');
        self::assertCount(1, $bar);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $bar->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $crawler->filter('[data-testid="puzzled-story"]')->text());

        $crawler = $browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-admin-preview"]'));
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-story"]'));
    }
}
