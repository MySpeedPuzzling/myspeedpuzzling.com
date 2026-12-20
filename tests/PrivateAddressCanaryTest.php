<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Services\PrivateAddress;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

/**
 * An address with a token opens the page for whoever has it, so it goes to nobody else: no Google Analytics on such a
 * page, the address in no Feedback link, no Turbo visit between it and a page with analytics (PrivateAddress,
 * .claude/rules/frontend.md "Private addresses"). Every route is asked, so a new page with a token is checked by itself;
 * a secret under a new name has to be decided here.
 */
final class PrivateAddressCanaryTest extends WebTestCase
{
    /** Route variables that read like a secret and are none, or whose route draws no page of the site */
    private const array NO_SECRET = [
        'code' => 'a player\'s public code',
        'key' => 'names a picture or a ready-made field; the pictures open for their signed-in owner',
        'signature' => 'signs the address of one picture - no page',
        'ticket' => 'hands a sign-in from the app to the browser once - a redirect, no page',
        'tokenId' => 'the id of an API token in a form\'s address - the token itself is never there',
    ];

    /** They draw the layout also for a token that opens nothing - so the walk below can not pass by finding no page */
    private const array PAGES = [
        'compete_page', 'online_join_page', 'participant_claim', 'gallery', 'password_reset', 'confirm_account_deletion',
        'email_preferences', 'newsletter_confirm', 'newsletter_confirmed', 'newsletter_unsubscribe', 'newsletter_unsubscribed',
    ];

    private const string CLAIM_TOKEN = 'C1aimJaneUnconnected22';

    public function testEverySecretOfAnAddressIsKnown(): void
    {
        $looksLikeSecret = [];

        foreach ($this->routes() as $route) {
            foreach (self::variables($route) as $variable) {
                if (preg_match('/token|secret|hash|signature|ticket|password|^(code|key|link|invite|sig)$/i', $variable) === 1) {
                    $looksLikeSecret[$variable] = true;
                }
            }
        }

        $decided = [...PrivateAddress::ROUTE_VARIABLES, ...array_keys(self::NO_SECRET)];
        sort($decided);
        ksort($looksLikeSecret);

        self::assertSame($decided, array_keys($looksLikeSecret), 'A secret goes into PrivateAddress::ROUTE_VARIABLES, anything else with its reason into NO_SECRET');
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
            self::assertSame(!in_array($name, PrivateAddress::TURBO_ROUTES, true), $privateAddress->needsOwnDocument(), $name);
            $requests->pop();

            // ...and the page to sign in on the way to it
            $requests->push(Request::create('/login?' . http_build_query(['return' => $path])));
            self::assertTrue($privateAddress->isPrivate(), 'signing in to ' . $name);
            $requests->pop();

            $checked[] = $name;
        }

        self::assertSame([], array_values(array_diff([...self::PAGES, ...PrivateAddress::TURBO_ROUTES], $checked)), 'renamed routes');

        $requests->push(Request::create('/login?return=/en/events'));
        self::assertFalse($privateAddress->isPrivate());
        $requests->pop();
    }

    public function testNoTokenPageTellsItsAddress(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // The control: an ordinary page has both
        $html = $this->open($browser, '/en/contact');
        self::assertStringContainsString('data-analytics-tracking-id-value="G-TESTING"', $html);
        self::assertMatchesRegularExpression('~/en/feedback\?url=[^"]*contact~', $html);
        self::assertStringNotContainsString('msp-private-address', $html);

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
     * On the web the claim ends on the event's page with a message: sent by the browser, for a Turbo visit out of a private
     * page loads the next one again - without the message. In the apps, which have no analytics, Turbo as before
     */
    public function testTheClaimIsSentByTheBrowserOnTheWebOnly(): void
    {
        $browser = $this->browser();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET claim_token = :token WHERE id = :id', ['token' => self::CLAIM_TOKEN, 'id' => CompetitionParticipantFixture::PARTICIPANT_UNCONNECTED]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $form = $browser->request('GET', '/en/claim/' . self::CLAIM_TOKEN)->filter('[data-claim-state] form');
        self::assertGreaterThan(0, $form->count());
        self::assertSame('false', $form->attr('data-turbo'));

        $app = $browser->request('GET', '/en/claim/' . self::CLAIM_TOKEN, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.3.0; Hotwire Native iOS; Turbo Native iOS;']);
        self::assertNull($app->filter('[data-claim-state] form')->attr('data-turbo'));
        self::assertCount(0, $app->filter('meta[name="msp-private-address"]'));
    }

    private function assertTellsNobody(string $html, string $path): void
    {
        self::assertStringNotContainsString('G-TESTING', $html, $path);
        self::assertDoesNotMatchRegularExpression('~/feedback\?[^"]*url=~', $html, $path);
        self::assertDoesNotMatchRegularExpression('~/how-progress-works\?[^"]*return=~', $html, $path);
        self::assertStringContainsString('<meta name="msp-private-address" content="1" data-turbo-track="reload">', $html, $path);
    }

    private function open(KernelBrowser $browser, string $path): string
    {
        $browser->request('GET', $path);

        return (string) $browser->getResponse()->getContent();
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        // One kernel for all the requests - a reboot would drop the global set here
        $browser->disableReboot();
        // Empty in the test environment - set, so "no analytics" cannot pass by itself
        self::getContainer()->get(Environment::class)->addGlobal('ga_tracking', 'G-TESTING');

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

            if (array_intersect(PrivateAddress::ROUTE_VARIABLES, $variables) === [] || ($methods !== [] && !in_array('GET', $methods, true)) || preg_match('~^/(api|internal-api)/|\.(\w+|\{ext\})$~', $route->getPath()) === 1) {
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

    /**
     * @return list<string>
     */
    private static function variables(Route $route): array
    {
        return array_values(array_filter($route->compile()->getPathVariables(), is_string(...)));
    }

    private function sample(string $variable, Route $route): string
    {
        if (in_array($variable, PrivateAddress::ROUTE_VARIABLES, true)) {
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
