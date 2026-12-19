<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardSignature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaic;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Who gets each Puzzled 2026 surface (live for everybody since 2026-12-11, docs/features/puzzled-2026.md): a guest, a
 * player and an admin ask every `puzzled_*` route, read from the router, so a new route cannot be missed - it fails
 * until the route has its entry in ROUTES. PuzzledFeature is the single decision point; a refused guest's 404 carries no
 * hint of the feature.
 */
final class PuzzledGateTest extends WebTestCase
{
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
     * answer per viewer (`expected`): an HTTP status or SIGN_IN (a POST is sent with `body` and a same-origin header -
     * the stateless CSRF token).
     *
     * A public page case names `public`: its owner is a made-up player with a solve of the year (code `GatePublic`,
     * asked as `gatepublic` - the code is case-insensitive), whether they turned the page on (`opted_in`), are private
     * (`private`) and confirmed the warning (`confirmed`). A mosaic case with `public` opens its owner's page too.
     *
     * A card case names `card`: whose card (a fixture player), which variant, and how its signed `{version}` is made
     * (`signed` = as the story hands it out - From my puzzles, `signed_dark` = the same in the Dark style,
     * `bad_signature`, `old_version` = signed, but not what the card is now, `other_locale` = signed for Czech, asked in
     * English, `other_style` = signed for Dark, asked as Light). Its 200 is shared-cacheable (`shared`) - a card URL's
     * bytes never change. A community card case names `community`: the variant and its `{version}` (`current` = as
     * the share step hands it out, `old_version`, `other_locale` = the Czech card's version asked in English,
     * `covers_style` = "From my puzzles", never offered on it).
     *
     * @var array<string, array<string, array{method: string, parameters: array<string, string>, query: array<string, string>, body?: array<string, string>, by_viewer?: array<string, array{parameters?: array<string, string>, query?: array<string, string>, body?: array<string, string>}>, card?: array{owner: string, variant: string, version: string}, community?: array{variant: string, version: string}, mosaic?: array{owner: string, version: string, public?: bool}, public?: array{opted_in: bool, private: bool, confirmed: bool}, shared?: bool, expected: array<string, int|string>}>>
     */
    private const array ROUTES = [
        'puzzled_story' => [
            'own story' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                // A guest watches the community's year (and is asked to sign in for their own) - Jan 2026-12-19
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            // The admin's read-only preview; the code in capitals - looked up case-insensitively
            'admin preview of another player' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => ['as' => 'PLAYER1'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
            ],
            'admin preview of an unknown code' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => ['as' => 'nobody-has-this-code'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
        ],
        // A player's own share image, by its signed URL (PuzzledCardSignature). Decided by the card's OWNER, never the
        // session - the apps' share bridge downloads it without cookies (the anonymous viewer here): the signature is the
        // gate
        'puzzled_card' => [
            "the admin's own Story, signed (cookieless for the anonymous viewer)" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'story', 'version' => 'signed'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            "the admin's own og image, signed" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'og', 'version' => 'signed'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            "a player's own Story, signed" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_REGULAR, 'variant' => 'story', 'version' => 'signed'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            "the admin's own Story in another style, signed" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'story', 'version' => 'signed_dark'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'signed for another style' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'story', 'version' => 'other_style'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            'a bad signature' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'story', 'version' => 'bad_signature'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            'an old card version, validly signed' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_REGULAR, 'variant' => 'story', 'version' => 'old_version'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            'signed for another language' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'card' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'variant' => 'story', 'version' => 'other_locale'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
        ],
        // The community's share image (a guest, a year without a solve yet): nobody's, unsigned - only the current card
        // in an offered style is drawn, the same bytes for everybody (Jan 2026-12-19)
        'puzzled_community_card' => [
            'the current Story' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'community' => ['variant' => 'story', 'version' => 'current'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'the current og image' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'cs'],
                'query' => [],
                'community' => ['variant' => 'og', 'version' => 'current'],
                'shared' => true,
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'an old card version' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'community' => ['variant' => 'story', 'version' => 'old_version'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            'the version of another language' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'community' => ['variant' => 'story', 'version' => 'other_locale'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            '"From my puzzles", never offered on it' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'community' => ['variant' => 'story', 'version' => 'covers_style'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
        ],
        // The colour slide's picture: asked by the story page itself, so the SESSION decides - the owner's own story
        // or an admin, whose ?as= preview shows it; a guest never. Always private, no-store.
        'puzzled_mosaic' => [
            "the admin's own mosaic" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'mosaic' => ['owner' => PlayerFixture::PLAYER_ADMIN, 'version' => 'current'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
            ],
            "a player's own mosaic: theirs, and an admin's preview" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'mosaic' => ['owner' => PlayerFixture::PLAYER_REGULAR, 'version' => 'current'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'an old mosaic version' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'mosaic' => ['owner' => PlayerFixture::PLAYER_REGULAR, 'version' => 'old_version'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            // The owner's opt-in public page shows the colour slide to its visitors - asked again on every request
            "the mosaic of an opened public page: anybody" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'mosaic' => ['owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'version' => 'current', 'public' => true],
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            "the mosaic of a page not turned on" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'mosaic' => ['owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'version' => 'current'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 200],
            ],
        ],
        // The opt-in public page (docs/features/puzzled-2026.md "The public page"): anybody, a guest too - only a page its
        // owner opened; every other case is the same 404, for an admin too (any year without opt-in only through the
        // `?as=` preview)
        'puzzled_public' => [
            'an opened page (the code in other letters)' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en', 'code' => 'gatepublic'],
                'query' => [],
                'public' => ['opted_in' => true, 'private' => false, 'confirmed' => false],
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'a page not turned on' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en', 'code' => 'GatePublic'],
                'query' => [],
                'public' => ['opted_in' => false, 'private' => false, 'confirmed' => false],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            "a private owner's page, warning not confirmed (went private after turning it on)" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en', 'code' => 'GatePublic'],
                'query' => [],
                'public' => ['opted_in' => true, 'private' => true, 'confirmed' => false],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
            "a private owner's page, warning confirmed" => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'cs', 'code' => 'GatePublic'],
                'query' => [],
                'public' => ['opted_in' => true, 'private' => true, 'confirmed' => true],
                'expected' => [self::ANONYMOUS => 200, self::PLAYER => 200, self::ADMIN => 200],
            ],
            'an unknown code' => [
                'method' => 'GET',
                'parameters' => ['_locale' => 'en', 'code' => 'nobody-has-this-code'],
                'query' => [],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 404, self::ADMIN => 404],
            ],
        ],
        // The owner's switch of their public page: always the signed-in player's own year; a guest has nothing to switch
        'puzzled_public_switch' => [
            'turning the own page on' => [
                'method' => 'POST',
                'parameters' => ['_locale' => 'en'],
                'query' => [],
                'body' => ['_token' => 'csrf-token', 'enabled' => '1'],
                'expected' => [self::ANONYMOUS => 404, self::PLAYER => 303, self::ADMIN => 303],
            ],
        ],
    ];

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
                "The route {$name} has no gate case. Add it to PuzzledGateTest::ROUTES (method, parameters, the expected status per viewer) - every Puzzled 2026 surface must say who may open it.",
            );
        }

        foreach (array_keys(self::ROUTES) as $name) {
            self::assertArrayHasKey($name, $routes, "PuzzledGateTest::ROUTES lists {$name}, which is not a route (renamed or removed?)");
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function gateCases(): iterable
    {
        foreach (self::ROUTES as $route => $cases) {
            foreach (array_keys($cases) as $case) {
                foreach (array_keys(self::VIEWERS) as $viewer) {
                    yield sprintf('%s, %s, %s', $route, $case, $viewer) => [$route, $case, $viewer];
                }
            }
        }
    }

    #[DataProvider('gateCases')]
    public function testTheGate(string $route, string $case, string $viewer): void
    {
        $request = self::request($route, $case);
        $expected = $request['expected'][$viewer];

        // Not in debug: a 404 is the real error page, not the exception page naming the controller
        $browser = self::createClient(['debug' => false]);

        $player = self::VIEWERS[$viewer];
        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        $own = $request['by_viewer'][$viewer] ?? [];
        $parameters = ($own['parameters'] ?? []) + $request['parameters'];

        if (isset($request['card'])) {
            $parameters = self::cardParameters($browser->getContainer(), $request['card'], $parameters['_locale']) + $parameters;
        }

        if (isset($request['community'])) {
            $parameters = self::communityCardParameters($browser->getContainer(), $request['community'], $parameters['_locale']) + $parameters;
        }

        if (isset($request['mosaic'])) {
            $parameters = self::mosaicParameters($browser->getContainer(), $request['mosaic']) + $parameters;
        }

        if (isset($request['public'])) {
            self::seedPublicPage($browser->getContainer(), $request['public']);
        }
        $query = ($own['query'] ?? []) + $request['query'];

        $url = $browser->getContainer()->get(RouterInterface::class)->generate($route, $parameters + $query);
        // A POST carries the stateless CSRF token: the double-submit value and a same-origin header
        $browser->request($request['method'], $url, $own['body'] ?? $request['body'] ?? [], server: $request['method'] === 'POST' ? ['HTTP_ORIGIN' => 'http://localhost'] : []);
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

        // A guest learns nothing from a refused URL (a signed-in player's 404 page has the menu row)
        if ($expected === 404 && $viewer === self::ANONYMOUS) {
            self::assertStringNotContainsString('Puzzled', $body, "{$url}: the 404 hints at the feature");
        }

        if ($expected === 200) {
            self::assertSame('noindex', $response->headers->get('X-Robots-Tag'), $url);

            if ($request['shared'] ?? false) {
                // Signed in or not: the card is the same bytes for everybody, its URL never changes them
                self::assertTrue($response->headers->hasCacheControlDirective('public'), $url . ' ' . $response->headers->get('Cache-Control'));
                self::assertFalse($response->headers->hasCacheControlDirective('immutable'), $url);
                self::assertSame('3600', $response->headers->getCacheControlDirective('max-age'), $url);
                self::assertFalse($response->headers->hasCacheControlDirective('private'), $url);
            } else {
                self::assertTrue($response->headers->hasCacheControlDirective('private'), $url);
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'), $url);
            }
        }
    }

    /**
     * The `variant`, `style`, `version` and `ext` of a card URL, made the way the story makes them (PuzzledCardUrls) - or
     * spoiled the way the case says
     *
     * @param array{owner: string, variant: string, version: string} $card
     * @return array<string, string>
     */
    private static function cardParameters(ContainerInterface $container, array $card, string $locale): array
    {
        $container->get(EnsureYearRecap::class)->ensure($card['owner'], 2026);
        $recap = $container->get(GetYearRecap::class)->forOwner($card['owner'], 2026);
        self::assertNotNull($recap);
        $facts = PuzzledCardFacts::of($recap, $container->get(GetPlayerProfile::class)->byId($card['owner']));
        $variant = PuzzledCardVariant::from($card['variant']);
        $urls = $container->get(PuzzledCardUrls::class);

        $style = in_array($card['version'], ['signed_dark', 'other_style'], true) ? PuzzledCardStyle::Dark : PuzzledCardStyle::default();
        $parameters = $urls->parameters($facts, $variant, $style, $card['version'] === 'other_locale' ? 'cs' : $locale);
        unset($parameters['_locale']);

        if ($card['version'] === 'other_style') {
            $parameters['style'] = PuzzledCardStyle::Light->value;
        }

        if ($card['version'] === 'bad_signature') {
            $parameters['version'] = substr($parameters['version'], 0, -1) . (str_ends_with($parameters['version'], '0') ? '1' : '0');
        }

        if ($card['version'] === 'old_version') {
            $parameters['version'] = $container->get(PuzzledCardSignature::class)->token($card['owner'], 2026, $variant, $style, $locale, '0123456789abcdef');
        }

        return $parameters;
    }

    /**
     * The `variant`, `style`, `version` and `ext` of the community's card URL as the share step hands it out (the Dark
     * default) - or spoiled the way the case says
     *
     * @param array{variant: string, version: string} $card
     * @return array<string, string>
     */
    private static function communityCardParameters(ContainerInterface $container, array $card, string $locale): array
    {
        $container->get(EnsureYearRecap::class)->ensureCommunity(2026);
        $recap = $container->get(GetYearRecap::class)->forCommunity(2026);
        self::assertNotNull($recap);
        $facts = PuzzledCardFacts::community(2026, $recap->community);
        $style = $card['version'] === 'covers_style' ? PuzzledCardStyle::Covers : PuzzledCardStyle::Dark;
        $parameters = $container->get(PuzzledCardUrls::class)->communityParameters($facts, PuzzledCardVariant::from($card['variant']), $style, $card['version'] === 'other_locale' ? 'cs' : $locale);
        unset($parameters['_locale']);

        if ($card['version'] === 'old_version') {
            $parameters['version'] = '0123456789abcdef';
        }

        return $parameters;
    }

    /**
     * The `playerId` and `version` of a mosaic URL as the story hands it out - the owner's year seeded with two analysed
     * puzzles first - or an old version
     *
     * @param array{owner: string, version: string, public?: bool} $mosaic
     * @return array<string, string>
     */
    private static function mosaicParameters(ContainerInterface $container, array $mosaic): array
    {
        $database = $container->get(Connection::class);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02] as $k => $puzzleId) {
            YearRecapSeeding::result($database, $mosaic['owner'], $puzzleId, sprintf('2026-03-0%d 10:00:00', $k + 1));
            $database->executeStatement("DELETE FROM puzzle_image_analysis WHERE puzzle_id = :id AND analyzer = 'colors'", ['id' => $puzzleId]);
            YearRecapSeeding::colours($database, $puzzleId, [['hex' => '#3366cc', 'share' => 0.6, 'family' => 'blue']], ['blue' => 0.6]);
        }

        $database->executeStatement('DELETE FROM player_year_recap WHERE player_id = :id', ['id' => $mosaic['owner']]);
        $container->get(EnsureYearRecap::class)->ensure($mosaic['owner'], 2026);
        $colours = $container->get(GetYearRecap::class)->forOwner($mosaic['owner'], 2026)?->colours;
        self::assertNotNull($colours);

        if ($mosaic['public'] ?? false) {
            $database->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => $mosaic['owner']]);
        }

        return [
            'playerId' => $mosaic['owner'],
            'version' => $mosaic['version'] === 'old_version' ? '0123456789abcdef' : $container->get(PuzzledMosaic::class)->versionOf($mosaic['owner'], $colours),
        ];
    }

    /**
     * The public page's owner: a made-up player with a solve of the year, their recap computed, the page as the case says
     *
     * @param array{opted_in: bool, private: bool, confirmed: bool} $public
     */
    private static function seedPublicPage(ContainerInterface $container, array $public): void
    {
        $database = $container->get(Connection::class);
        $ownerId = YearRecapSeeding::player($database, 'GatePublic', private: $public['private'], name: 'Gate Publicova');
        YearRecapSeeding::result($database, $ownerId, PuzzleFixture::PUZZLE_500_01, '2026-03-03 10:00:00');
        $container->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $database->executeStatement(
            'UPDATE player_year_recap SET public_page_enabled = :on, public_page_confirmed_while_private = :confirmed WHERE player_id = :id',
            ['on' => $public['opted_in'], 'confirmed' => $public['confirmed'], 'id' => $ownerId],
            ['on' => ParameterType::BOOLEAN, 'confirmed' => ParameterType::BOOLEAN],
        );
    }

    /**
     * One request of ROUTES, typed as the map allows (the constant's literal type has no optional keys)
     *
     * @return array{method: string, parameters: array<string, string>, query: array<string, string>, body?: array<string, string>, by_viewer?: array<string, array{parameters?: array<string, string>, query?: array<string, string>, body?: array<string, string>}>, card?: array{owner: string, variant: string, version: string}, community?: array{variant: string, version: string}, mosaic?: array{owner: string, version: string, public?: bool}, public?: array{opted_in: bool, private: bool, confirmed: bool}, shared?: bool, expected: array<string, int|string>}
     */
    private static function request(string $route, string $case): array
    {
        return self::ROUTES[$route][$case];
    }

    public function testTheAdminPreviewNamesThePlayerAndOwnStoryHasNoBar(): void
    {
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
