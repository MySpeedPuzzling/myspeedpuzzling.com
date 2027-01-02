<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Services\PrivateAddress;
use SpeedPuzzling\Web\Services\SocialLogin\SocialLoginStateStore;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\SocialUserProfile;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookup;
use Twig\Environment;

/**
 * An address with a token opens the page for whoever has it, so it goes to nobody else: no Google Analytics on such a
 * page, the address in no Feedback link (PrivateAddress, .claude/rules/frontend.md "Private addresses"). Every route is
 * asked, so a new page with a token is checked by itself; a new name in an address has to be decided here. What Google
 * Analytics hears of the other pages: AnalyticsScriptTest.
 *
 * The pages are asked for with the dark look on for everybody, whatever its switch says today: it puts more into them.
 */
final class PrivateAddressCanaryTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    /** Names of `{variables}` that say what is shown, not who may see it. An `…Id` is the same: it opens nothing by itself */
    private const string ORDINARY_VARIABLES = '_locale action analyzer answer cardLocale category countryCode decision ean edition
        editionSlug ext fold format group id idOrSlug kind list modal mode month name notice page part period photoFingerprint pieces piecesCount
        platform provider roundSlug scope seriesSlug size slug standingSlug style tab tableNumber topic type variant version year';

    /** The same for `?parameters=` */
    private const string ORDINARY_PARAMETERS = '_locale _profile above action after all as ask asked attention auto back backup bag batch
        before below borrower box boxes brand by cancel card case category change chip choose collection collection_id comment competition
        confirm context count country cursor date day days delete_return display division done draft duplicate_confirmed ean edition editing entrant
        entries entriesKnown entry error event event_collection events favorites field filter first first_attempt first_try flags flow
        focus for form format frame from from_detail from_round group group_players hear hint idea ids import input joined kind labels lang last last_time
        layout league left lent_out_row limit list live locale location logo makes merge method mine missing mode moment month months name new next nextAfter not_on_list notice obs offset
        online onlyFavorites order organization origin other other_player_id own owner pace pace_confirmed page paper part participant
        path people period photo pieces plan player popover priceLookupKey productId prompt propose puzzle puzzlers q query
        recurring ref request resolution return returnTo return_title round round_choice row rows saved scope search seconds seed
        seen select sent series sheet show shown signals_page since skip social social_link_provider social_link_result sort
        source sourceCollectionId standing start status step store structure suggest suggested_for suggested_seconds summary surface tab table tag taken_back
        taken team tests theme ticked tier time to total type tz unboxed view viewer waitlist was weak_signals week who';

    /**
     * Names that may well be a secret, and are none only where they are read today (variables and parameters). Another
     * controller with the same name is asked about again: a secret goes into PrivateAddress, anything else here
     */
    private const array NO_SECRET_HERE = [
        'code' => [
            'ProfileLinkController' => 'a player\'s public code',
            'PuzzledPublicPageController' => 'a player\'s public code',
        ],
        'key' => [
            'AddReadyMadeCustomFieldController' => 'names a ready-made field',
            'MonthRecapPictureController' => 'a picture, for its signed-in owner only',
            'ResultPictureSourceController' => 'a picture, for its signed-in owner only',
        ],
        'claimMark' => ['RemoveEventResultClaimController' => 'names a claim of a result - who may open it is asked of the signed-in player'],
        'eventKey' => ['ResultsImportEventController' => 'an event in the organiser\'s own list'],
        'tagKey' => ['PutPuzzleTagCorrectionController' => 'a tag', 'DeletePuzzleTagCorrectionController' => 'a tag'],
        'signature' => ['SharedPictureController' => 'signs one picture - no page', 'ResultStoryCardController' => 'signs one picture - no page'],
        'expires' => ['SharedPictureController' => 'a time', 'SignInLinkCheckController' => 'a time; comes with `hash`'],
        'ticket' => ['NativeBrowserTicketOpenController' => 'used up by a redirect, no page'],
        'user' => ['SignInLinkCheckController' => 'comes with `hash`'],
        'state' => [
            'ConnectWjpfController' => 'names how the pairing ended',
            'SocialLoginCallbackController' => 'a redirect, no page',
            'SocialLoginAuthenticator' => 'a redirect, no page',
        ],
        'challenge' => [
            'NativeAuthStartController' => 'the hash of a secret the app keeps; a redirect, no page of the layout',
            'EventRoundResultsController' => 'one ranking of a round',
            'EditionRoundResultsController' => 'one ranking of a round',
        ],
        'callback' => ['NativeAuthStartController' => 'a kind of way back to the app', 'NativeAuthConfirmController' => 'a kind of way back to the app'],
        'secret' => ['AddPuzzleToRoundController' => 'how the last puzzle was hidden'],
        'check' => ['ResultsImportEventController' => 'the id of a check, for the organiser only', 'ConfirmResultsImportController' => 'the id of a check, for the organiser only', 'ResultsImportController' => 'the id of a check, for the organiser only'],
        'e' => ['ResultImageController' => 'opens one picture - no page'],
        'url' => ['FeedbackController' => 'the page a message is about - never a private one (below)'],
        'email' => ['TestLoginController' => 'the test environment only'],
        'person' => ['GuestClaimsController' => 'a player\'s public code to look in their pairs/teams for the signed-in player - a private or blocked one shows nothing (docs/features/pairs-and-teams/guest-claims.md)', 'ApiPartyController' => 'the id of a place on a stopwatch\'s list - answered with JSON, a 404 for everybody but the player whose place it is', 'ApiStopwatchClockController' => 'the same place, for the clock several phones share'],
        'guest' => ['GuestClaimPreviewController' => 'a guest\'s key (a folded name) in a pair/team - the page is the signed-in player\'s own, a private or blocked partner is a 404'],
        'userId' => ['TestLoginController' => 'the test environment only'],
        'appTransactionId' => ['AppleIntroOfferEligibilityController' => 'the app asks, answered with JSON'],
        'merge_request' => ['PuzzleBoxCardController' => 'the id of a merge request, for moderators only'],
        'door' => ['OnlineVenueQrController' => 'a switch (=1) for the download with the door key - the organisation\'s team only, a file, no page'],
        'quiet' => ['SearchPuzzleByEanController' => 'a switch (=1): a barcode nobody has is not written down as a missed scan - answered with JSON, no page'],
    ];

    /** They draw the layout also for a token that opens nothing - so the walk below can not pass by finding no page */
    private const array PAGES = [
        'compete_page', 'online_join_page', 'participant_claim', 'guest_registration_link', 'gallery', 'password_reset',
        'confirm_account_deletion', 'undo_email_change', 'stopwatch_join',
        'email_preferences', 'newsletter_confirm', 'newsletter_confirmed', 'newsletter_unsubscribe', 'newsletter_unsubscribed',
    ];

    private const string DARK_SHEET = '/build/dark.test.css';

    private const string CLAIM_TOKEN = 'C1aimJaneUnconnected22';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testEveryNameInAnAddressIsDecided(): void
    {
        $undecided = [];

        foreach ($this->routes() as $route) {
            $controller = $route->getDefault('_controller');
            $controller = is_string($controller) ? basename(strtr(explode('::', $controller)[0], '\\', '/')) : '';

            foreach (self::variables($route) as $name) {
                if (!PrivateAddress::isSecretVariable($name) && !str_ends_with($name, 'Id') && !self::isDecided($name, self::ORDINARY_VARIABLES, $controller)) {
                    $undecided[] = sprintf('{%s} of %s', $name, $controller);
                }
            }
        }

        $read = [];

        foreach (new Finder()->files()->in(dirname(__DIR__) . '/src')->name('*.php') as $file) {
            preg_match_all('/\bquery->(?:get\w*|has|all)\(\s*\'([^\']+)\'/', $file->getContents(), $names);

            // The venue QR code's key is read by its constant (one name for the address, the reader and the redactor)
            if (preg_match('/\bquery->(?:get\w*|has)\(\s*VenueDoorKeys::QUERY_PARAMETER\b/', $file->getContents()) === 1) {
                $read[] = VenueDoorKeys::QUERY_PARAMETER;
            }

            foreach ($names[1] as $name) {
                $read[] = $name;

                if (!in_array($name, PrivateAddress::QUERY_PARAMETERS, true) && !self::isDecided($name, self::ORDINARY_PARAMETERS, $file->getBasename('.php'))) {
                    $undecided[] = sprintf('?%s= of %s', $name, $file->getBasename('.php'));
                }
            }
        }

        self::assertSame([], array_values(array_unique($undecided)), 'Does it open something for whoever has it? Then PrivateAddress has to know it; anything else goes into this test\'s lists');
        self::assertSame([], array_values(array_diff(PrivateAddress::QUERY_PARAMETERS, $read, ['_hash'])), 'nobody reads it any more (_hash is UriSigner\'s)');
    }

    public function testEveryRouteWithATokenIsPrivate(): void
    {
        $container = self::getContainer();
        $privateAddress = $container->get(PrivateAddress::class);
        $requests = $container->get(RequestStack::class);
        $checked = [];

        foreach ($this->tokenRoutes() as $name => $path) {
            $matched = $container->get(RouterInterface::class)->match($path);
            $request = Request::create($path);
            $request->attributes->add($matched + ['_route_params' => array_filter($matched, static fn (string $key): bool => $key[0] !== '_', ARRAY_FILTER_USE_KEY)]);
            $requests->push($request);

            self::assertTrue($privateAddress->isPrivate(), $name);
            $requests->pop();

            // ...and the page to sign in on the way to it
            $requests->push(Request::create('/login?' . http_build_query(['return' => $path])));
            self::assertTrue($privateAddress->isPrivate(), 'signing in to ' . $name);
            $requests->pop();

            $checked[] = $name;
        }

        self::assertSame([], array_values(array_diff(self::PAGES, $checked)), 'renamed routes');

        foreach (
            [
            '/en/claim-voucher?code=GIFT' => true,
            '/login?return=' . urlencode('/en/claim-voucher?code=GIFT') => true,
            '/login?return=/en/events' => false,
            '/en/puzzle?return=https://other.test/en/claim/' . self::CLAIM_TOKEN => false,
            '/en/claim-voucher' => false,
            ] as $address => $private
        ) {
            $requests->push(Request::create($address));
            self::assertSame($private, $privateAddress->isPrivate(), $address);
            $requests->pop();
        }
    }

    public function testNoTokenPageTellsItsAddress(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // The control: an ordinary page has both
        $html = $this->open($browser, '/en/contact');
        self::assertStringContainsString(self::DARK_SHEET, $html);
        self::assertStringContainsString('data-analytics-tracking-id-value="G-TESTING"', $html);
        self::assertMatchesRegularExpression('~/en/feedback\?url=[^"]*contact~', $html);

        $pages = [];

        foreach ($this->tokenRoutes() as $name => $path) {
            $html = $this->open($browser, $path);

            // A redirect, a picture, the projector's own page, Symfony's page of an exception: not the site's layout
            if ($browser->getResponse()->headers->has('X-Debug-Exception') || !str_contains($html, 'data-controller="pwa-lifecycle')) {
                continue;
            }

            $pages[] = $name;
            $this->assertTellsNobody($html, $path);
        }

        self::assertSame([], array_values(array_diff(self::PAGES, $pages)), 'pages the walk no longer reaches');
    }

    /**
     * The pages a real token opens - and the way to sign in from them
     */
    public function testThePagesBehindARealTokenTellNobodyEither(): void
    {
        $browser = $this->browser();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET claim_token = :token WHERE id = :id', ['token' => self::CLAIM_TOKEN, 'id' => CompetitionParticipantFixture::PARTICIPANT_UNCONNECTED]);
        $container->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
        $joinToken = $database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        self::assertIsString($joinToken);

        $claim = '/en/claim/' . self::CLAIM_TOKEN;

        $html = '';
        $paths = [
            '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS,
            '/en/join/' . $joinToken,
            $claim,
            '/login?return=' . $claim,
            '/register?return=' . $claim,
            // An e-mailed link to sign in, opened by a guest
            '/login-link/check?user=canary&expires=1893456000&hash=canary',
            '/login-link?return=' . $claim,
        ];

        foreach ($paths as $path) {
            $html = $this->open($browser, $path);
            self::assertResponseIsSuccessful($path);
            $this->assertTellsNobody($html, $path);
        }

        // Answered without the token in the address, and still on the way back to it: the same document goes on
        $browser->submit((new Crawler($html, 'http://localhost/login-link'))->filter('form[action="/login-link"]')->form(['email' => 'nobody']), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertTellsNobody((string) $browser->getResponse()->getContent(), $claim);

        // An ordinary sign-in is counted as before
        self::assertStringContainsString('G-TESTING', $this->open($browser, '/login'));
    }

    /**
     * The answer to a form is drawn at the address the browser already has, which may carry what the form sent in its body:
     * this page knows nothing of `?token=`. Google Analytics is there and hears only the path (AnalyticsScriptTest)
     */
    public function testAFormShownAgainPutsItsTokenIntoNoLink(): void
    {
        $browser = $this->browser();
        $token = self::getContainer()->get(SocialLoginStateStore::class)->parkRegistration(
            new SocialUserProfile(provider: OauthProvider::Google, providerUserId: 'canary', email: 'canary@example.com', emailVerified: true, name: 'Canary'),
            'en',
        );

        $this->assertTellsNobody($this->open($browser, '/register/social?token=' . $token), 'the page');

        // Without `terms`
        $browser->request('POST', '/register/social', ['token' => $token]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $again = new Crawler((string) $browser->getResponse()->getContent());
        self::assertGreaterThan(0, $again->filter('input[value="' . $token . '"]')->count());
        self::assertCount(0, $again->filter('[href*="' . $token . '"], [action*="' . $token . '"], meta[content*="' . $token . '"]'));
    }

    /**
     * The address of an error page may be a personal link with a typo, which no route knows
     */
    public function testAnErrorPageHasNoAnalytics(): void
    {
        $browser = $this->browser();

        foreach ([403, 404, 429, 500] as $status) {
            $html = $this->open($browser, '/_error/' . $status);
            self::assertStringContainsString('data-controller="pwa-lifecycle', $html);
            self::assertStringNotContainsString('G-TESTING', $html, (string) $status);
        }
    }

    /**
     * The pages of the apps' sign-in open in the phone's browser, where analytics would load: each is a page of its own,
     * without any script, light or dark
     */
    #[TestWith(['nobody'])]
    #[TestWith(['everybody'])]
    public function testTheAppsSignInPagesHaveNoAnalytics(string $darkMode): void
    {
        $browser = $this->browser($darkMode);
        $confirmation = self::getContainer()->get(NativeAuthHandoffStore::class)->parkConfirmation(new NativeAuthPendingConfirmation(
            provider: OauthProvider::Google,
            challenge: 'canary',
            expiresAt: self::getContainer()->get(ClockInterface::class)->now()->modify('+1 hour'),
            csrfNonce: 'canary',
            registrationToken: 'canary',
        ));
        $browser->getCookieJar()->set(new Cookie('msp_native_confirm', $confirmation));

        $pages = [
            // The page of a finished sign-in, which leads nowhere
            '/native/auth/callback?callback=https&token=' . str_repeat('a', 64) => [Response::HTTP_OK, 'native-auth-callback'],
            '/native/auth/google/confirm' => [Response::HTTP_OK, 'native-confirm-sign-in'],
            // A one-time link of the app, used up
            '/native/browser/t/' . str_repeat('a', 64) => [Response::HTTP_GONE, '<h1 class="text-dark">'],
        ];

        foreach ($pages as $path => [$status, $page]) {
            $html = $this->open($browser, $path);

            self::assertResponseStatusCodeSame($status, $path);
            self::assertStringContainsString($page, $html);
            self::assertSame($darkMode === 'everybody', str_contains($html, '<style media='), $path . ' with its dark colours');
            self::assertStringNotContainsString('G-TESTING', $html, $path);
            self::assertStringNotContainsString('<script', $html, $path);
            self::assertStringNotContainsString('<a ', $html, $path);
        }
    }

    private function assertTellsNobody(string $html, string $path): void
    {
        self::assertStringNotContainsString('G-TESTING', $html, $path);
        self::assertDoesNotMatchRegularExpression('~/feedback\?[^"]*url=~', $html, $path);
        self::assertDoesNotMatchRegularExpression('~/how-progress-works\?[^"]*return=~', $html, $path);
    }

    private function open(KernelBrowser $browser, string $path): string
    {
        $browser->request('GET', $path);

        return (string) $browser->getResponse()->getContent();
    }

    private function browser(string $darkMode = 'everybody'): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('DARK_MODE', $darkMode);
        $browser = self::createClient();
        // One kernel for all the requests - a reboot would drop the global set here
        $browser->disableReboot();
        // Empty in the test environment - set, so "no analytics" cannot pass by itself
        self::getContainer()->get(Environment::class)->addGlobal('ga_tracking', 'G-TESTING');

        // The build's own sheets and a dark one, as in AppearanceTest
        /** @var array{entrypoints: array<string, array{css?: list<string>, js?: list<string>}>} $built */
        $built = json_decode((string) file_get_contents(dirname(__DIR__) . '/public/build/entrypoints.json'), true, flags: JSON_THROW_ON_ERROR);
        $built['entrypoints']['dark'] = ['css' => [self::DARK_SHEET]];
        $file = sys_get_temp_dir() . '/' . uniqid('entrypoints', true) . '.json';
        file_put_contents($file, json_encode($built, JSON_THROW_ON_ERROR));
        $sheets = new EntrypointLookup($file);
        $sheets->getCssFiles('dark');
        $sheets->reset();
        unlink($file);
        self::getContainer()->set('webpack_encore.entrypoint_lookup[_default]', $sheets);

        return $browser;
    }

    /**
     * Every GET route of ours with a token in its path, in English, with a token of the right shape that opens nothing
     *
     * @return array<string, string> route name => path
     */
    private function tokenRoutes(): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $paths = [];

        foreach ($this->routes() as $routeName => $route) {
            $methods = $route->getMethods();
            $variables = self::variables($route);

            if (!array_any($variables, PrivateAddress::isSecretVariable(...)) || ($methods !== [] && !in_array('GET', $methods, true)) || preg_match('~^/(api|internal-api)/|\.(\w+|\{ext\})$~', $route->getPath()) === 1) {
                continue;
            }

            $canonical = $route->getDefault('_canonical_route');
            $name = is_string($canonical) ? $canonical : $routeName;
            $parameters = is_string($canonical) || in_array('_locale', $variables, true) ? ['_locale' => 'en'] : [];

            foreach ($variables as $variable) {
                if ($variable !== '_locale') {
                    $parameters[$variable] = $this->sample($variable, $route);
                }
            }

            $paths[$name] = $router->generate($name, $parameters);
        }

        return $paths;
    }

    private static function isDecided(string $name, string $ordinary, string $where): bool
    {
        return in_array($name, preg_split('/\s+/', $ordinary) ?: [], true) || isset(self::NO_SECRET_HERE[$name][$where]);
    }

    /**
     * @return list<string>
     */
    private static function variables(Route $route): array
    {
        return array_values(array_filter($route->compile()->getPathVariables(), is_string(...)));
    }

    private function sample(string $variable, Route $route): string
    {
        if (PrivateAddress::isSecretVariable($variable)) {
            foreach (['UnknownTokenHereAbc222', str_repeat('a', 32), str_repeat('a', 64)] as $token) {
                if (preg_match('#^(?:' . ($route->getRequirement($variable) ?? '.+') . ')$#', $token) === 1) {
                    return $token;
                }
            }
        }

        return match (true) {
            str_ends_with($variable, 'Id') => CompetitionFixture::COMPETITION_WJPC_2024,
            $variable === 'provider' => 'google',
            default => throw new \LogicException(sprintf('No sample for {%s} of %s - add one', $variable, $route->getPath())),
        };
    }

    /**
     * @return array<string, Route>
     */
    private function routes(): array
    {
        return array_filter(
            self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all(),
            static function (Route $route): bool {
                $controller = $route->getDefault('_controller');

                return is_string($controller) && str_starts_with($controller, 'SpeedPuzzling\\Web\\');
            },
        );
    }
}
