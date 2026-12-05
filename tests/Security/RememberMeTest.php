<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * Always-on sliding 30-day remember-me on the main firewall (no checkbox).
 *
 * Several of these started as regression guards for the Auth0 migration window,
 * when the Auth0 authenticator failed on every single request and Symfony's
 * stock RememberMeListener deletes the cookie on every login failure. They stay:
 * any authenticator that fails on plain page views would break them again.
 *
 * Seeded emails are randomized per run - the login rate limiter's cache is not
 * rolled back between tests or runs, so a reused address accumulates
 * failed-attempt budget and turns tests flaky.
 */
final class RememberMeTest extends WebTestCase
{
    private const string PASSWORD = 'remember-me-test-password';

    private const string COOKIE_NAME = 'REMEMBERME';

    private const int LIFETIME = 2592000;

    public function testLoginIssuesARememberMeCookieWithoutAnyCheckbox(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember1', 'remember.one');

        // No _remember_me parameter is sent anywhere - always_remember_me carries it
        $this->submitLogin($browser, $email, self::PASSWORD);

        $cookie = $this->responseCookie($browser);
        self::assertNotNull($cookie, 'Every successful sign-in must mint a remember-me cookie');
        self::assertNotSame('', (string) $cookie->getValue());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertSame('/', $cookie->getPath());

        // 30 days out in real time (a cookie expires on the browser's clock, never the frozen one), give or take the
        // second the request took
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        self::assertEqualsWithDelta(time() + self::LIFETIME, $cookie->getExpiresTime(), 30);
    }

    /**
     * The session and the remember-me cookie must agree on how long "stay signed
     * in" lasts, because SlidingLoginCookiesSubscriber renews the two together
     * and a visitor is signed out as soon as the shorter of them lapses.
     *
     * Neither cookie renews itself - see config/packages/framework.php. Without
     * that subscriber both expire 30 days after the password was typed, however
     * active the visitor has been.
     */
    public function testSessionLifetimeMatchesTheRememberMeLifetime(): void
    {
        $browser = self::createClient();

        $sessionLifetime = $browser->getContainer()->getParameter('session.storage.options')['gc_maxlifetime'];

        self::assertSame(
            self::LIFETIME,
            $sessionLifetime,
            'Session gc_maxlifetime and remember_me lifetime must stay in step - see config/packages/framework.php',
        );
    }

    /**
     * The regression guard for the bug that once blocked this feature: an
     * authenticator failing on every request after login (the migration-era
     * Auth0 one did) makes core's listener clear the cookie it had just issued -
     * remember-me would never outlive one page view.
     */
    public function testRememberMeCookieSurvivesLaterRequests(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember2', 'remember.two');

        $this->submitLogin($browser, $email, self::PASSWORD);
        self::assertNotNull($browser->getCookieJar()->get(self::COOKIE_NAME));

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        // SlidingLoginCookiesSubscriber may RENEW the cookie here (that is its
        // job), but nothing may DELETE it: a deletion cookie carries an empty
        // value and an expiry in the past.
        $onResponse = $this->responseCookie($browser);

        if ($onResponse !== null) {
            self::assertNotSame('', (string) $onResponse->getValue(), 'A renewal must not be a deletion cookie');
            // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
            self::assertGreaterThan(time(), $onResponse->getExpiresTime());
        }

        self::assertNotNull(
            $browser->getCookieJar()->get(self::COOKIE_NAME),
            'A later page view must not delete the remember-me cookie',
        );
    }

    public function testExpiredSessionIsRestoredFromTheCookieAndTheCookieSlides(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember3', 'remember.three');

        $this->submitLogin($browser, $email, self::PASSWORD);

        $this->dropEverythingButTheRememberMeCookie($browser);

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token, 'A visitor with only a remember-me cookie must be signed back in');
        self::assertInstanceOf(UserAccount::class, $token->getUser());
        self::assertSame('msp|remember3', $token->getUserIdentifier());

        // Sliding window: consuming the cookie re-issues it with a fresh 30 days
        // (SignatureRememberMeHandler::processRememberMe), so an active user is
        // never signed out
        $reissued = $this->responseCookie($browser);
        self::assertNotNull($reissued, 'Consuming the cookie must re-issue it');
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        self::assertEqualsWithDelta(time() + self::LIFETIME, $reissued->getExpiresTime(), 30);
    }

    public function testAnonymousResponsesCarryNoRememberMeCookieAndStaySharedCacheable(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        // #164: a deletion cookie would both leak a Set-Cookie onto every
        // anonymous page and make AnonymousCacheHeadersSubscriber bail out of
        // shared caching.
        self::assertSame([], $browser->getResponse()->headers->getCookies());

        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('public', $cacheControl);
        self::assertStringContainsString('s-maxage=60', $cacheControl);
    }

    public function testFailedLoginStillClearsTheCookie(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember4', 'remember.four');

        $this->submitLogin($browser, $email, self::PASSWORD);
        self::assertNotNull($browser->getCookieJar()->get(self::COOKIE_NAME));

        // A real failed sign-in drops the cookie (core RememberMeListener)
        $this->submitLogin($browser, $email, 'wrong-password');

        self::assertNull($browser->getCookieJar()->get(self::COOKIE_NAME));
    }

    public function testLogoutClearsTheCookie(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember5', 'remember.five');

        $this->submitLogin($browser, $email, self::PASSWORD);
        self::assertNotNull($browser->getCookieJar()->get(self::COOKIE_NAME));

        // The sign-out link in base.html.twig points at /logout, the firewall's
        // own logout path
        $browser->request('GET', '/logout');

        self::assertResponseRedirects('/');
        self::assertNull($browser->getCookieJar()->get(self::COOKIE_NAME));
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testChangingThePasswordInvalidatesExistingCookies(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember6', 'remember.six');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);

        // signature_properties: a password reset signs every device out
        $this->mutateAccount($browser, 'msp|remember6', static function (UserAccount $account): void {
            $account->changePassword(password_hash('a-completely-new-password', PASSWORD_ARGON2ID));
        });

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        self::assertNull(
            $browser->getContainer()->get(TokenStorageInterface::class)->getToken(),
            'A cookie signed with the old password must no longer authenticate',
        );
    }

    public function testChangingTheEmailInvalidatesExistingCookies(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember7', 'remember.seven');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);

        $this->mutateAccount($browser, 'msp|remember7', static function (UserAccount $account): void {
            $account->changeEmail(sprintf('moved+%s@example.com', bin2hex(random_bytes(4))));
        });

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * The remember-me handler loads through UserAccountProvider, which answers a
     * missing account with UserNotFoundException - "invalid cookie, stay
     * anonymous". During the migration window the firewall's chain provider fell
     * through to the Auth0 provider here instead, whose JsonException was a 500
     * on every page for up to 30 days.
     */
    public function testDeletedAccountWithAValidCookieDegradesToAnonymous(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember8', 'remember.eight');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $account = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId('msp|remember8');
        self::assertNotNull($account);
        $entityManager->remove($account);
        $entityManager->flush();

        $browser->request('GET', '/en/puzzle');

        self::assertResponseIsSuccessful();
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * FrankenPHP worker mode keeps the kernel and every service alive across
     * requests, so anything the remember-me machinery stashes on a service
     * instead of on the Request would bleed between visitors. disableReboot()
     * reproduces that exactly: one container, three consecutive requests from
     * three different visitors.
     *
     * The handler writes its cookie into the current Request's attributes
     * (AbstractRememberMeHandler::createCookie) and the listener is readonly,
     * so there is nowhere for it to leak - this pins that down.
     */
    public function testCookieDoesNotLeakBetweenVisitorsInWorkerMode(): void
    {
        $browser = self::createClient();
        // Same kernel instance for every request from here on
        $browser->disableReboot();

        $emailOne = $this->seedAccount($browser, 'msp|remember9', 'remember.nine');
        $emailTwo = $this->seedAccount($browser, 'msp|remember10', 'remember.ten');

        $this->submitLogin($browser, $emailOne, self::PASSWORD);
        $cookieOne = $this->responseCookie($browser);
        self::assertNotNull($cookieOne);

        // Visitor 2: brand new, no cookies. Must get neither a token nor a cookie.
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/puzzle');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [],
            $browser->getResponse()->headers->getCookies(),
            'A cookie minted for the previous visitor must not reappear on an anonymous response',
        );
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());

        // Visitor 3: signs in as somebody else and must get their own cookie
        $this->submitLogin($browser, $emailTwo, self::PASSWORD);
        $cookieTwo = $this->responseCookie($browser);

        self::assertNotNull($cookieTwo);
        self::assertNotSame((string) $cookieOne->getValue(), (string) $cookieTwo->getValue());
        self::assertSame(
            'msp|remember10',
            RememberMeDetails::fromRawCookie((string) $cookieTwo->getValue())->getUserIdentifier(),
            'The cookie must carry the identity that just signed in',
        );
        self::assertSame(
            'msp|remember9',
            RememberMeDetails::fromRawCookie((string) $cookieOne->getValue())->getUserIdentifier(),
        );
    }

    /**
     * The regression guard for the bug that made always-on remember-me useless in
     * practice: the cookie authenticated fine, but the resulting RememberMeToken
     * is not "full fledged", so all 125 IsGranted('IS_AUTHENTICATED_FULLY') gates
     * in src/Controller rejected it. The entry point then sent the visitor to
     * /login, and /login - seeing a user in the token storage - sent them straight
     * back to the page that had just rejected them. Opening the app after the
     * session died was an infinite redirect, which reads to a user as "it logged
     * me out again".
     */
    public function testRememberMeRestoredVisitorReachesTheSignedInAreaInsteadOfLooping(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember11', 'remember.eleven');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);

        $browser->request('GET', '/en/my-profile');

        // This account has no Player row, so my_profile redirects to the homepage.
        // What matters is where it does NOT send them.
        $location = (string) $browser->getResponse()->headers->get('Location');

        self::assertStringNotContainsString(
            '/login',
            $location,
            'A visitor restored from the remember-me cookie must not be bounced to the login page',
        );
        self::assertNotNull(
            $browser->getContainer()->get(TokenStorageInterface::class)->getToken(),
            'The remember-me cookie must still authenticate the request',
        );
    }

    /**
     * Neither cookie renews itself (see config/packages/framework.php), so without
     * SlidingLoginCookiesSubscriber both expire 30 days after the password was
     * typed no matter how active the visitor is. The subscriber re-sends them, at
     * most once a day.
     */
    public function testBothLoginCookiesSlideOnALaterPageViewAndThenThrottle(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember12', 'remember.twelve');

        $this->submitLogin($browser, $email, self::PASSWORD);

        // First page view after login: no renewal has been recorded in the session
        // yet, so both cookies are re-sent with a fresh 30-day window. This is also
        // what rescues everyone who was already signed in when this shipped.
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        $rememberMe = $this->responseCookie($browser);
        self::assertNotNull($rememberMe, 'The remember-me cookie must be renewed on a later page view');
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        self::assertEqualsWithDelta(time() + self::LIFETIME, $rememberMe->getExpiresTime(), 30);

        $sessionCookie = $this->responseCookieNamed($browser, $this->sessionName($browser));
        self::assertNotNull($sessionCookie, 'The session cookie must be renewed alongside it');

        // Second page view: inside the throttle window, so nothing is re-sent.
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        self::assertNull(
            $this->responseCookie($browser),
            'Renewal must be throttled - one Set-Cookie per visitor per day, not one per request',
        );
    }

    /**
     * The bug: a sign-out deleted the cookie, but a request already on its way (a held page load, an app's badge poll)
     * still carried the old copy - and a signature cookie stayed valid until it expired, so that request signed the
     * player straight back in and handed the browser a fresh cookie and session after the deletion.
     */
    public function testTheOldCookieNoLongerSignsInAfterASignOut(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember13', 'remember.thirteen');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $oldCookie = $browser->getCookieJar()->get(self::COOKIE_NAME);
        self::assertNotNull($oldCookie);

        $browser->request('GET', '/logout');
        self::assertNull($browser->getCookieJar()->get(self::COOKIE_NAME));

        // The held request: the old remember-me cookie, no session
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($oldCookie);
        $browser->request('GET', '/en/puzzle');

        self::assertResponseIsSuccessful();
        self::assertNull(
            $browser->getContainer()->get(TokenStorageInterface::class)->getToken(),
            'A remember-me cookie issued before the sign-out must not sign the player back in',
        );
        $this->assertNoFreshLoginCookie($browser);
    }

    /**
     * The same in the apps, with what a held badge poll really carries: the old session cookie AND the old
     * remember-me cookie.
     */
    public function testAHeldBadgePollOfTheAppsDoesNotSignThePlayerBackIn(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', NativeChromeTest::ios('button', 'auth-state', 'nav-badges'));
        $this->mutateAccount($browser, PlayerFixture::PLAYER_REGULAR_USER_ID, static function (UserAccount $account): void {
            $account->changePassword(password_hash(self::PASSWORD, PASSWORD_ARGON2ID));
        });
        $email = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId(PlayerFixture::PLAYER_REGULAR_USER_ID)?->email;
        self::assertIsString($email);

        $this->submitLogin($browser, $email, self::PASSWORD);
        $browser->request('GET', '/native/unread-counts');
        self::assertResponseStatusCodeSame(200, 'Signed in, the poll answers the counts');

        $heldCookies = $browser->getCookieJar()->all();

        $browser->request('GET', '/logout');
        self::assertResponseRedirects('/native/en/signed-out');

        $this->replaceCookies($browser, $heldCookies);
        $browser->request('GET', '/native/unread-counts');

        self::assertResponseStatusCodeSame(204, 'After the sign-out the poll answers as for a guest');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
        $this->assertNoFreshLoginCookie($browser);
    }

    /**
     * A device whose session had already ended signs out on the strength of the cookie alone - that sign-out must
     * revoke the cookie too.
     */
    public function testASignOutOnTheCookieAloneRevokesIt(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember14', 'remember.fourteen');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);
        $oldCookie = $browser->getCookieJar()->get(self::COOKIE_NAME);
        self::assertNotNull($oldCookie);

        $browser->request('GET', '/logout');

        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($oldCookie);
        $browser->request('GET', '/en/puzzle');

        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * /logout is a GET without a CSRF token: another site can sign a visitor out with a link. That ends this device
     * only, as it always did - a foreign page must not end the remember-me of all the player's devices.
     */
    public function testACrossSiteSignOutEndsOnlyThisDevice(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember18', 'remember.eighteen');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $otherDevicesCookie = $browser->getCookieJar()->get(self::COOKIE_NAME);
        self::assertNotNull($otherDevicesCookie);

        $browser->request('GET', '/logout', server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseRedirects('/');
        self::assertNull($browser->getCookieJar()->get(self::COOKIE_NAME), 'This device is signed out as before');

        // A copy of the cookie (another device's, minted at the same time) still signs in: nothing was revoked
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($otherDevicesCookie);
        $browser->request('GET', '/en/puzzle');

        self::assertSame('msp|remember18', $browser->getContainer()->get(TokenStorageInterface::class)->getToken()?->getUserIdentifier());
    }

    /**
     * Deploy safety: the cookies in everybody's browsers were signed with ['email', 'password']. Until an account
     * signs out, its generation is 0 and the cookie must check out exactly as before - no mass sign-out.
     */
    public function testACookieSignedBeforeTheSignOutGenerationExistedStillSignsIn(): void
    {
        $browser = self::createClient();
        $this->seedAccount($browser, 'msp|remember15', 'remember.fifteen');
        $account = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId('msp|remember15');
        self::assertNotNull($account);

        $legacyHasher = new SignatureHasher(
            PropertyAccess::createPropertyAccessor(),
            ['email', 'password'],
            $browser->getContainer()->getParameter('kernel.secret'),
        );
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        $expires = time() + 3600;
        $legacyCookie = new RememberMeDetails('msp|remember15', $expires, $legacyHasher->computeSignatureHash($account, $expires));

        $browser->getCookieJar()->set(new BrowserCookie(self::COOKIE_NAME, $legacyCookie->toString()));
        $browser->request('GET', '/en/puzzle');

        self::assertSame(
            'msp|remember15',
            $browser->getContainer()->get(TokenStorageInterface::class)->getToken()?->getUserIdentifier(),
            'A cookie signed before this change must keep the player signed in',
        );
    }

    /**
     * The scope of a sign-out: every remember-me cookie of the account (a signature cookie names no device), but no
     * other device's session. Another device stays signed in and its next renewal hands it a cookie that works again.
     */
    public function testAnotherDeviceStaysSignedInAndItsNextRenewalGivesItAWorkingCookie(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|remember16', 'remember.sixteen');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $otherDevice = $browser->getCookieJar()->all();

        $browser->getCookieJar()->clear();
        $this->submitLogin($browser, $email, self::PASSWORD);
        $browser->request('GET', '/logout');

        // The other device, on its session; first page view since its sign-in = its renewal is due
        $this->replaceCookies($browser, $otherDevice);
        $browser->request('GET', '/en/puzzle');

        self::assertSame('msp|remember16', $browser->getContainer()->get(TokenStorageInterface::class)->getToken()?->getUserIdentifier());
        self::assertNotNull($this->responseCookie($browser), 'The renewal must re-issue the remember-me cookie');

        // ... and that cookie works on its own
        $this->dropEverythingButTheRememberMeCookie($browser);
        $browser->request('GET', '/en/puzzle');

        self::assertSame('msp|remember16', $browser->getContainer()->get(TokenStorageInterface::class)->getToken()?->getUserIdentifier());
    }

    /**
     * The race the generation alone cannot close: a request signs in from the cookie a moment BEFORE the sign-out
     * bumps the generation, and its answer (a new session) arrives after the sign-out's. RememberMeSignInRaceGuard
     * reads the generation again before that answer leaves.
     */
    public function testARememberMeSignInThatRacedASignOutEndsSignedOut(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $email = $this->seedAccount($browser, 'msp|remember17', 'remember.seventeen');

        $this->submitLogin($browser, $email, self::PASSWORD);
        $this->dropEverythingButTheRememberMeCookie($browser);

        // The sign-out on the other connection commits while this request runs, after its cookie checked out
        $connection = $browser->getContainer()->get(Connection::class);
        $signOutMeanwhile = static function () use ($connection): void {
            $connection->executeStatement(
                "UPDATE user_account SET remember_me_generation = remember_me_generation + 1 WHERE user_id = 'msp|remember17'",
            );
        };
        $dispatcher = $browser->getContainer()->get('event_dispatcher');
        $dispatcher->addListener(KernelEvents::RESPONSE, $signOutMeanwhile, 50);

        $browser->request('GET', '/en/puzzle');
        $dispatcher->removeListener(KernelEvents::RESPONSE, $signOutMeanwhile);

        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
        $this->assertNoFreshLoginCookie($browser);

        // Nothing it left behind signs in: not the session it started, not a cookie
        $browser->request('GET', '/en/puzzle');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * @param array<BrowserCookie> $cookies
     */
    private function replaceCookies(KernelBrowser $browser, array $cookies): void
    {
        $browser->getCookieJar()->clear();

        foreach ($cookies as $cookie) {
            $browser->getCookieJar()->set($cookie);
        }
    }

    /**
     * No remember-me cookie with a value - nothing that would sign the browser in again. A deletion cookie is fine.
     */
    private function assertNoFreshLoginCookie(KernelBrowser $browser): void
    {
        $cookie = $this->responseCookie($browser);

        self::assertTrue(
            $cookie === null || $cookie->getValue() === null || $cookie->getValue() === '' || $cookie->isCleared(),
            'The answer must not hand out a fresh remember-me cookie',
        );
    }

    private function sessionName(KernelBrowser $browser): string
    {
        $session = $browser->getContainer()->get('session.factory')->createSession();

        return $session->getName();
    }

    private function responseCookieNamed(KernelBrowser $browser, string $name): null|Cookie
    {
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    private function responseCookie(KernelBrowser $browser): null|Cookie
    {
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::COOKIE_NAME) {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * Simulates an expired/lost session while keeping the remember-me cookie -
     * the only situation in which the cookie is actually consumed. Clearing the
     * whole jar and putting one cookie back avoids depending on the session
     * cookie's name, which differs between the mock storage and production.
     */
    private function dropEverythingButTheRememberMeCookie(KernelBrowser $browser): void
    {
        $jar = $browser->getCookieJar();
        $rememberMe = $jar->get(self::COOKIE_NAME);
        self::assertNotNull($rememberMe);

        $jar->clear();
        $jar->set($rememberMe);
    }

    /**
     * @param callable(UserAccount): void $mutate
     */
    private function mutateAccount(KernelBrowser $browser, string $userId, callable $mutate): void
    {
        $container = $browser->getContainer();
        $account = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);

        $mutate($account);

        $container->get(EntityManagerInterface::class)->flush();
    }

    private function submitLogin(KernelBrowser $browser, string $email, string $password): void
    {
        $browser->request('POST', '/login', [
            'email' => $email,
            'password' => $password,
            '_csrf_token' => 'csrf-token',
        ], [], [
            // Stateless CSRF validates same-origin via Origin; BrowserKit sends none
            'HTTP_ORIGIN' => 'http://localhost',
        ]);
    }

    private function seedAccount(KernelBrowser $browser, string $userId, string $emailPrefix): string
    {
        $email = sprintf('%s+%s@example.com', $emailPrefix, bin2hex(random_bytes(4)));
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->changePassword(password_hash(self::PASSWORD, PASSWORD_ARGON2ID));

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->flush();

        return $email;
    }
}
