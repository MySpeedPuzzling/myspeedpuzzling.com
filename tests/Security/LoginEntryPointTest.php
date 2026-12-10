<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An anonymous visitor sent to the login page must cost nothing on the server.
 *
 * This is the point of carrying the destination in `?return=`: a protected URL
 * is reachable by anyone, crawlers included, and there are 332
 * IsGranted/denyAccessUnlessGranted sites in this codebase. Every anonymous hit
 * used to write a session row (and a cookie) purely to remember a destination
 * nobody would come back for - production's sessions table reached 3,434,070
 * rows / 1.8 GB, a sample of which was 68,450/68,524 anonymous.
 */
final class LoginEntryPointTest extends WebTestCase
{
    public function testProtectedPageRedirectsToLoginCarryingTheDestination(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/admin/referrals');

        self::assertResponseRedirects('/login?return=/admin/referrals');
    }

    public function testQueryStringSurvivesInTheDestination(): void
    {
        $browser = self::createClient();

        // The OAuth2 authorize URL is the case that matters: its query string
        // *is* the request, so losing it would break third-party app sign-in
        $browser->request('GET', '/oauth2/authorize?client_id=abc&scope=profile%3Aread');

        $location = (string) $browser->getResponse()->headers->get('Location');

        self::assertStringStartsWith('/login?return=/oauth2/authorize', $location);
        self::assertStringContainsString('client_id', $location);
        self::assertStringContainsString('scope', $location);
    }

    public function testAnonymousRedirectStartsNoSessionAndSetsNoCookie(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/admin/referrals');

        self::assertResponseRedirects();
        self::assertSame(
            [],
            $browser->getResponse()->headers->getCookies(),
            'Sending an anonymous visitor to login must not cost a session row or a cookie',
        );
        self::assertFalse(
            $browser->getRequest()->getSession()->isStarted(),
            'No session may be started for an anonymous hit on a protected page',
        );
    }

    public function testLoginPageItselfIsNotOfferedAsADestination(): void
    {
        $browser = self::createClient();

        // Would otherwise loop the visitor back to the page they are already on
        $browser->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('name="return"', (string) $browser->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function appUserAgents(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            yield $platform => [$userAgent];
        }
    }

    /**
     * /login is a modal route of the apps' path configuration: a page visit redirected there opened an empty sheet on
     * Android (tester report 2026-12-09). The apps get an ordinary page that offers the sign-in instead.
     */
    #[DataProvider('appUserAgents')]
    public function testAGuestInTheAppsGetsTheSignInToContinuePage(string $userAgent): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/de/profil-bearbeiten', server: ['HTTP_USER_AGENT' => $userAgent]);

        self::assertResponseRedirects('/native/de/anmeldung-erforderlich?return=/de/profil-bearbeiten');
        self::assertSame([], $browser->getResponse()->headers->getCookies());

        $browser->request('GET', '/oauth2/authorize?client_id=abc&scope=profile%3Aread', server: ['HTTP_USER_AGENT' => $userAgent]);
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/native/en/sign-in-required?return=/oauth2/authorize', $location);
        self::assertStringContainsString('client_id', $location);
        self::assertStringContainsString('scope', $location);
    }

    #[DataProvider('appUserAgents')]
    public function testFramesAndLiveComponentsInTheAppsKeepThePlainRedirect(string $userAgent): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseRedirects('/login?return=/en/edit-profile');

        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent, 'HTTP_ACCEPT' => 'application/vnd.live-component+html']);
        self::assertResponseRedirects('/login?return=/en/edit-profile');
    }
}
