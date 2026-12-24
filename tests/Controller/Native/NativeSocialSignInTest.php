<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OauthIdentity;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Controller\Native\NativeAuthStartController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\Native\NativeAuthCallbackPolicy;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Tests\ConfiguresSocialLoginProviders;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\SocialLoginHttpMock;
use SpeedPuzzling\Web\Value\NativeAuthHandoff;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The apps' social sign-in hand-off end to end (docs/features/mobile-apps/social-sign-in.md), against the mocked
 * provider HTTP of SocialLoginFlowTest: begin in the app's WebView → start + provider callback in the system browser →
 * complete in the WebView.
 *
 * One KernelBrowser plays both: the WebView and the system browser have separate cookie jars on the devices, so each leg
 * swaps the jar's content (withJar()) - which is exactly what makes the verifier cookie a binding.
 */
final class NativeSocialSignInTest extends WebTestCase
{
    use ConfiguresSocialLoginProviders;

    private const string APP_UA = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in social-sign-in-https]';

    /** A shell that can run the hand-off but cannot receive the https callback (Android without Auth Tab) */
    private const string SCHEME_ONLY_APP_UA = 'Mozilla/5.0 (Linux; Android 14) MySpeedPuzzling Android/1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in]';

    private const string ANDROID_BROWSER_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';

    private const string OLD_APP_UA = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';

    private const string BROWSER_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile Safari/604.1';

    /** @var array<string, list<Cookie>> */
    private array $jars = ['webview' => [], 'browser' => []];

    private string $currentJar = 'webview';

    private null|string $lastVerifier = null;

    private null|string $lastFailureLocation = null;

    private null|string $lastBeginCallback = null;

    /** The test client's host: the claimed https callback is built absolute on the site the browser is on */
    private const string HTTPS_CALLBACK = 'http://localhost/native/auth/callback';

    protected function setUp(): void
    {
        SocialLoginHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreSocialLoginEnv();

        parent::tearDown();
    }

    public function testHandOffSignsTheWebViewInAndNeverTheSystemBrowser(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native1+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native1-{$suffix}");

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-native1-{$suffix}", returnPath: '/en/marketplace');

        // The system browser came back with no session and no remember-me of its own
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            self::assertNotSame('REMEMBERME', $cookie->getName());
        }
        $this->withJar($browser, 'browser');
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseStatusCodeSame(302, 'The system browser must not be signed in by the hand-off');

        $result = $this->complete($browser, $token);

        self::assertSame(['location' => '/en/marketplace'], $result);
        $this->assertRememberMeCookieIssued($browser);
        $this->assertWebViewSignedIn($browser);

        $authenticator = $browser->getContainer()->get(Connection::class)->fetchOne(
            "SELECT authenticator FROM auth_audit_log WHERE event_type = 'oauth_login' AND user_account_id = :id",
            ['id' => $userAccount->id->toString()],
        );
        self::assertSame('social:google', $authenticator);
    }

    public function testTokenIsSingleUse(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native2+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native2-{$suffix}");

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-native2-{$suffix}");

        self::assertArrayHasKey('location', $this->complete($browser, $token));

        // A replay with the right verifier cookie (from a WebView not signed in yet): still refused, the hand-off is gone
        $this->setVerifierCookieInJar($browser, 'replay');
        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token, jar: 'replay'));
        $this->assertNotSignedIn($browser, 'replay');
    }

    public function testTokenWithoutTheVerifierCookieIsRefusedAndNotBurned(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native3+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native3-{$suffix}");

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-native3-{$suffix}");

        // Another app caught the token through the custom scheme: its own WebView, no verifier
        $this->withJar($browser, 'thief');
        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token, jar: 'thief'));

        // ... and a verifier of its own (it ran begin itself) does not help either
        $this->begin($browser, jar: 'thief');
        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token, jar: 'thief'));
        $this->assertNotSignedIn($browser, 'thief');

        // The real app still completes: a wrong verifier does not burn the token
        self::assertArrayHasKey('location', $this->complete($browser, $token));
        $this->assertWebViewSignedIn($browser);
    }

    /**
     * Session swap: the attacker ran the whole flow for their own account (they hold their own token AND verifier) and
     * gets the victim's app to submit the token. The victim's WebView holds a different verifier, or none.
     */
    public function testAttackersOwnTokenCannotSignAVictimIn(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $attacker = $this->seedAccount($browser, "attacker+{$suffix}@example.com");
        $this->seedIdentity($browser, $attacker, "g-attacker-{$suffix}");

        $challenge = $this->begin($browser, jar: 'attacker');
        $token = $this->systemBrowserLeg($browser, $challenge, "g-attacker-{$suffix}", webViewJar: 'attacker');

        // The victim's WebView: started nothing, or a sign-in of its own
        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token, jar: 'victim'));
        $this->begin($browser, jar: 'victim');
        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token, jar: 'victim'));
        $this->assertNotSignedIn($browser, 'victim');
    }

    public function testExpiredHandOffIsRefused(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native4+{$suffix}@example.com");

        $verifier = NativeAuthBinding::newVerifier();
        $store = $browser->getContainer()->get(NativeAuthHandoffStore::class);
        $token = $store->issue(new NativeAuthHandoff(
            provider: OauthProvider::Google,
            challenge: NativeAuthBinding::challengeOf($verifier),
            // The cache entry is still there, the hand-off is past its two minutes on the app clock
            expiresAt: TestClock::now()->modify('-1 second'),
            userId: $userAccount->userId,
        ));

        $this->withJar($browser, 'webview');
        $browser->getCookieJar()->set(new Cookie('msp_native_auth', $verifier, null, '/', 'localhost'));

        self::assertSame(['message' => $this->stateInvalidMessage()], $this->complete($browser, $token));
        $this->assertNotSignedIn($browser, 'webview');
    }

    public function testHandOffForAnotherProviderIsRefused(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google, OauthProvider::Facebook);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native5+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native5-{$suffix}");

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-native5-{$suffix}");

        self::assertSame(
            ['message' => "Signing in with Facebook took too long or was opened twice. Please try again."],
            $this->complete($browser, $token, provider: 'facebook'),
        );
    }

    public function testNewPlayerContinuesInTheInterstitialInsideTheWebView(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $email = "native-new+{$suffix}@gmail.com";

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-new-{$suffix}", email: $email);

        $result = $this->complete($browser, $token);
        self::assertArrayHasKey('location', $result);
        self::assertStringStartsWith('/register/social?token=', $result['location']);

        $crawler = $browser->request('GET', $result['location']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, $crawler->text());

        // Nobody is signed in and nothing is created before the player confirms there
        $this->assertNotSignedIn($browser, 'webview');
        self::assertFalse($browser->getContainer()->get(Connection::class)->fetchOne(
            'SELECT 1 FROM user_account WHERE email = :email',
            ['email' => $email],
        ));

        // Confirming in the WebView creates the account and signs THIS WebView in
        parse_str((string) parse_url($result['location'], PHP_URL_QUERY), $query);
        self::assertIsString($query['token'] ?? null);
        $this->withJar($browser, 'webview');
        $browser->request('POST', '/register/social', ['token' => $query['token'], 'terms' => '1']);
        self::assertResponseRedirects();
        $this->assertRememberMeCookieIssued($browser);
        $this->assertWebViewSignedIn($browser);
        self::assertEquals(1, $browser->getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM user_account WHERE email = :email',
            ['email' => $email],
        ));
    }

    public function testCancelAtTheProviderLeavesTheSheetWithItsReason(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $challenge = $this->begin($browser);
        $state = $this->start($browser, $challenge);
        $browser->request('GET', "/login/social/google/callback?state={$state}&error=access_denied");

        self::assertSame(
            NativeAuthBinding::CALLBACK_URI . '?error=provider_cancelled&provider=google',
            $browser->getResponse()->headers->get('Location'),
        );
        self::assertResponseStatusCodeSame(303);

        self::assertSame(
            ['message' => 'You cancelled signing in with Google. Nothing was changed.'],
            $this->complete($browser, null, error: 'provider_cancelled'),
        );
    }

    public function testRule3RefusalTravelsAsItsCodeAndIsAudited(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $email = "native-r3+{$suffix}@example.com";
        $this->seedAccount($browser, $email);

        $challenge = $this->begin($browser);
        $state = $this->start($browser, $challenge);
        $this->queueGoogleExchange("g-r3-{$suffix}", $email, emailVerified: false);
        $browser->request('GET', "/login/social/google/callback?state={$state}&code=fake-code");

        self::assertSame(
            NativeAuthBinding::CALLBACK_URI . '?error=' . SocialLoginFailureReason::ProviderEmailUnverified->value . '&provider=google',
            $browser->getResponse()->headers->get('Location'),
        );

        $code = $browser->getContainer()->get(Connection::class)->fetchOne(
            "SELECT metadata->>'code' FROM auth_audit_log WHERE event_type = 'login_failure' AND email = :email AND metadata->>'native' = 'true'",
            ['email' => $email],
        );
        self::assertSame(SocialLoginFailureReason::ProviderEmailUnverified->value, $code);

        $result = $this->complete($browser, null, error: SocialLoginFailureReason::ProviderEmailUnverified->value);
        self::assertArrayHasKey('message', $result);
        self::assertStringContainsString('Google has not confirmed that the address belongs to you', $result['message']);
    }

    public function testFailureReturnsToSignInKeepingOnlyASafeReturn(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $this->complete($browser, null, error: 'provider_cancelled', return: '/en/marketplace');
        self::assertSame('/login?return=/en/marketplace', rawurldecode((string) $this->lastFailureLocation));

        $this->complete($browser, null, error: 'provider_cancelled', return: '//evil.example.com');
        self::assertSame('/login', $this->lastFailureLocation);
    }

    public function testUnknownFailureCodeShowsTheGenericMessage(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        self::assertSame(
            ['message' => "Signing in with Google didn't work. Please try again, or sign in with your e-mail."],
            $this->complete($browser, null, error: '<script>alert(1)</script>'),
        );
    }

    public function testOffSiteReturnNeverBecomesTheLocation(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native6+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native6-{$suffix}");

        $challenge = $this->begin($browser);
        $token = $this->systemBrowserLeg($browser, $challenge, "g-native6-{$suffix}", returnPath: 'https://evil.example.com/');

        $result = $this->complete($browser, $token);
        self::assertArrayHasKey('location', $result);
        self::assertStringNotContainsString('evil', $result['location']);
        self::assertStringContainsString('my-profile', $result['location']);
    }

    public function testConfirmationPageNamesTheAccountAndMintsNothingBeforeContinue(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-c1+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-c1-{$suffix}");

        $challenge = $this->begin($browser);
        $this->toConfirmationPage($browser, $challenge, "g-native-c1-{$suffix}");

        $crawler = $browser->getCrawler();
        // The seeded player has no name: its code stands in
        self::assertStringStartsWith('#NS', $crawler->filter('[data-testid="native-confirm-name"]')->text());
        self::assertSame('na•••@example.com', $crawler->filter('[data-testid="native-confirm-email"]')->text());

        // Reloading the page still mints nothing and keeps the same pending sign-in
        $browser->request('GET', '/native/auth/google/confirm');
        self::assertResponseIsSuccessful();
        $this->assertNoHandOffToken($browser);
    }

    public function testContinueNeedsTheFormNonceAndAWrongOneEndsTheSignIn(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-c2+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-c2-{$suffix}");

        $challenge = $this->begin($browser);
        $nonce = $this->toConfirmationPage($browser, $challenge, "g-native-c2-{$suffix}");

        $browser->request('POST', '/native/auth/google/confirm', ['action' => 'continue']);
        self::assertSame($this->schemeError('state_invalid'), $browser->getResponse()->headers->get('Location'));

        // The pending sign-in is gone: even the right nonce mints nothing now
        $this->withJar($browser, 'browser');
        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertSame($this->schemeError('state_invalid'), $browser->getResponse()->headers->get('Location'));
    }

    public function testContinueFromAnotherBrowserIsRefused(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-c3+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-c3-{$suffix}");

        $challenge = $this->begin($browser);
        $nonce = $this->toConfirmationPage($browser, $challenge, "g-native-c3-{$suffix}");

        // Somebody who learnt the nonce but does not hold this browser's cookie (another app, a cross-site form)
        $this->withJar($browser, 'other-browser');
        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertSame($this->schemeError('state_invalid'), $browser->getResponse()->headers->get('Location'));

        // The player's own Continue still works
        $this->withJar($browser, 'browser');
        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        $token = $this->tokenFromTheScheme($browser);

        self::assertArrayHasKey('location', $this->complete($browser, $token));
        $this->assertWebViewSignedIn($browser);
    }

    public function testCancelOnTheConfirmationPageLeavesForTheAppAndMintsNothing(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-c4+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-c4-{$suffix}");

        $challenge = $this->begin($browser);
        $nonce = $this->toConfirmationPage($browser, $challenge, "g-native-c4-{$suffix}");

        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'cancel']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($this->schemeError('provider_cancelled'), $browser->getResponse()->headers->get('Location'));

        $this->withJar($browser, 'browser');
        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertSame($this->schemeError('state_invalid'), $browser->getResponse()->headers->get('Location'));

        self::assertSame(
            ['message' => 'You cancelled signing in with Google. Nothing was changed.'],
            $this->complete($browser, null, error: 'provider_cancelled'),
        );
        $this->assertNotSignedIn($browser, 'webview');
    }

    public function testSecondContinueMintsNothing(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-c5+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-c5-{$suffix}");

        $challenge = $this->begin($browser);
        $nonce = $this->toConfirmationPage($browser, $challenge, "g-native-c5-{$suffix}");
        $cookies = array_values($browser->getCookieJar()->all());

        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        $this->tokenFromTheScheme($browser);

        // The same POST again, with the cookie put back (the answer cleared it)
        foreach ($cookies as $cookie) {
            $browser->getCookieJar()->set($cookie);
        }
        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertSame($this->schemeError('state_invalid'), $browser->getResponse()->headers->get('Location'));
    }

    public function testNewPlayerConfirmsWithTheMaskedEmail(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $challenge = $this->begin($browser);
        $this->toConfirmationPage($browser, $challenge, "g-new-c6-{$suffix}", email: "native-new-c6+{$suffix}@gmail.com");

        $crawler = $browser->getCrawler();
        self::assertCount(0, $crawler->filter('[data-testid="native-confirm-name"]'));
        self::assertSame('na•••@gmail.com', $crawler->filter('[data-testid="native-confirm-email"]')->text());
    }

    public function testGoogleAlwaysShowsItsAccountChooserInTheAppsOnly(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $challenge = $this->begin($browser);
        $this->start($browser, $challenge);
        parse_str((string) parse_url((string) $browser->getResponse()->headers->get('Location'), PHP_URL_QUERY), $native);
        self::assertSame('select_account', $native['prompt'] ?? null);

        $browser->request('GET', '/login/social/google');
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $browser->getResponse()->headers->get('Location'), PHP_URL_QUERY), $web);
        self::assertArrayNotHasKey('prompt', $web, 'The web flow keeps its options');
    }

    /**
     * The verified https callback (social-sign-in.md, "Verified https callback"): a shell that can receive it asks for
     * it at the start, and from then on every exit - the token after Continue, a cancel, a provider error, a pending
     * sign-in that expired - goes to https://<site>/native/auth/callback, never to the custom scheme any app can claim.
     */
    public function testHttpsCallbackFlowNeverAnswersWithTheCustomScheme(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-h1+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-h1-{$suffix}");

        $challenge = $this->begin($browser);
        self::assertSame('https', $this->lastBeginCallback, 'begin tells the page to ask the shell for the https callback');

        $nonce = $this->toConfirmationPage($browser, $challenge, "g-native-h1-{$suffix}", returnPath: '/en/marketplace', callback: 'https');
        $form = $browser->getCrawler()->filter('form')->attr('action');
        self::assertSame('/native/auth/google/confirm?callback=https', $form);

        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertResponseStatusCodeSame(303);
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::HTTPS_CALLBACK . '?token=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['token'] ?? null);

        $this->withJar($browser, 'webview');
        self::assertSame(['location' => '/en/marketplace'], $this->complete($browser, $query['token']));
        $this->assertWebViewSignedIn($browser);
    }

    public function testHttpsCallbackFailuresStayOnTheHttpsCallback(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        // Cancelled at the provider
        $challenge = $this->begin($browser);
        $state = $this->start($browser, $challenge, callback: 'https');
        $browser->request('GET', "/login/social/google/callback?state={$state}&error=access_denied");
        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::HTTPS_CALLBACK . '?error=provider_cancelled&provider=google', $browser->getResponse()->headers->get('Location'));

        // Cancel on our confirmation page
        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-h2+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-h2-{$suffix}");
        $nonce = $this->toConfirmationPage($browser, $this->begin($browser), "g-native-h2-{$suffix}", callback: 'https');
        $browser->request('POST', '/native/auth/google/confirm?callback=https', ['_nonce' => $nonce, 'action' => 'cancel']);
        self::assertSame(self::HTTPS_CALLBACK . '?error=provider_cancelled&provider=google', $browser->getResponse()->headers->get('Location'));

        // The pending sign-in is gone (used up): the mode comes from the URL, still no custom scheme
        $browser->request('POST', '/native/auth/google/confirm?callback=https', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertSame(self::HTTPS_CALLBACK . '?error=state_invalid&provider=google', $browser->getResponse()->headers->get('Location'));

        // A shell that did not ask for https keeps the custom scheme (old binaries, iOS < 17.4, no Auth Tab)
        $state = $this->start($browser, $this->begin($browser));
        $browser->request('GET', "/login/social/google/callback?state={$state}&error=access_denied");
        self::assertSame($this->schemeError('provider_cancelled'), $browser->getResponse()->headers->get('Location'));
    }

    /**
     * A token can travel only where the pending sign-in says - a `?callback=` added to the Continue POST cannot move a
     * scheme-mode token to another place, or an https-mode one to the custom scheme.
     */
    public function testTheCallbackModeOfATokenComesFromTheServerNeverFromTheUrl(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $suffix = bin2hex(random_bytes(4));
        $userAccount = $this->seedAccount($browser, "native-h3+{$suffix}@example.com");
        $this->seedIdentity($browser, $userAccount, "g-native-h3-{$suffix}");

        $nonce = $this->toConfirmationPage($browser, $this->begin($browser), "g-native-h3-{$suffix}", callback: 'https');
        $browser->request('POST', '/native/auth/google/confirm?callback=scheme', ['_nonce' => $nonce, 'action' => 'continue']);
        self::assertStringStartsWith(self::HTTPS_CALLBACK . '?token=', (string) $browser->getResponse()->headers->get('Location'));
    }

    /**
     * The claimed https callback is caught by the sign-in sheet before it loads; a browser that does not hand it to the
     * app shows a page that sends the player back - never a redirect onwards, never the token, never a referrer.
     */
    public function testTheHttpsCallbackPageWhenABrowserDidNotHandItToTheApp(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);
        $token = str_repeat('ab', 32);

        $crawler = $browser->request('GET', '/native/auth/callback?token=' . $token);

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        self::assertStringNotContainsString($token, (string) $response->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="native-auth-callback"]'));
        self::assertCount(0, $crawler->filter('script[src]'));
    }

    /**
     * `begin` asks for the https callback only a shell that advertises it (bridge component social-sign-in-https) and
     * only where the platform's switch is on (NativeAuthCallbackPolicy) - the production default is off.
     */
    public function testBeginOffersHttpsOnlyToACapableShellOnAPlatformWhereItIsOn(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $this->begin($browser);
        self::assertSame('https', $this->lastBeginCallback);

        $browser->setServerParameter('HTTP_USER_AGENT', self::SCHEME_ONLY_APP_UA);
        $browser->request('POST', '/native/auth/google/begin');
        self::assertSame('scheme', $this->jsonOf($browser)['callback'] ?? null, 'A shell without the capability is never asked for https');
    }

    public function testTheHttpsCallbackIsSwitchedPerPlatformWithoutARelease(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();
        // One container for every request of this test, so the swapped policy stays
        $browser->disableReboot();
        self::getContainer()->set(NativeAuthCallbackPolicy::class, new NativeAuthCallbackPolicy(false, true, true, true));

        $this->begin($browser);
        self::assertSame('scheme', $this->lastBeginCallback, 'The iOS switch off sends iOS shells back to the custom scheme');
    }

    /**
     * `schemeFallback` (social-sign-in.md "Callback policy", R3-2): the shell switches to the custom scheme after a
     * cancelled https attempt only when `start` would accept it on its platform - per platform, both ways
     */
    public function testBeginTellsTheShellWhetherTheSchemeFallbackExistsOnItsPlatform(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);

        // Production default: open on both platforms
        self::assertSame([true, true], $this->schemeFallbackAnswers(null));
        self::assertSame([false, true], $this->schemeFallbackAnswers(new NativeAuthCallbackPolicy(true, true, false, true)), 'iOS closed, Android open');
        self::assertSame([true, false], $this->schemeFallbackAnswers(new NativeAuthCallbackPolicy(true, true, true, false)), 'iOS open, Android closed');
    }

    /**
     * @return array{mixed, mixed} what `begin` answered as `schemeFallback` to the iOS and the Android shell
     */
    private function schemeFallbackAnswers(null|NativeAuthCallbackPolicy $policy): array
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        // One container for both requests, so the swapped policy stays
        $browser->disableReboot();

        if ($policy !== null) {
            self::getContainer()->set(NativeAuthCallbackPolicy::class, $policy);
        }

        $this->begin($browser);
        $ios = $this->jsonOf($browser)['schemeFallback'] ?? null;
        $browser->setServerParameter('HTTP_USER_AGENT', self::SCHEME_ONLY_APP_UA);
        $browser->request('POST', '/native/auth/google/begin');

        return [$ios, $this->jsonOf($browser)['schemeFallback'] ?? null];
    }

    /**
     * Closing the downgrade (social-sign-in.md "Callback policy"): with the platform's scheme fallback off, a start
     * without `callback=https` - an attacker's, or our own shell's fallback - never ends at the custom scheme. The
     * platform is the system browser's: claiming another one in `begin` does not help.
     */
    public function testAClosedCustomSchemeIsRefusedAtTheStartByTheSystemBrowsersPlatform(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();
        // One container for every request of this test, so the swapped policy stays
        $browser->disableReboot();
        self::getContainer()->set(NativeAuthCallbackPolicy::class, new NativeAuthCallbackPolicy(true, true, false, true));

        $challenge = $this->begin($browser);
        $this->withJar($browser, 'browser');
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);

        $crawler = $browser->request('GET', '/native/auth/google/start?challenge=' . $challenge);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($browser->getResponse()->headers->has('Location'));
        self::assertCount(1, $crawler->filter('[data-testid="native-auth-scheme-refused"]'));

        // https mode on iOS is still fine
        $browser->request('GET', '/native/auth/google/start?challenge=' . $challenge . '&callback=https');
        self::assertResponseRedirects();
        self::assertStringContainsString('accounts.google.com', (string) $browser->getResponse()->headers->get('Location'));

        // Android keeps its scheme fallback (on): Chrome without Auth Tab
        $browser->setServerParameter('HTTP_USER_AGENT', self::ANDROID_BROWSER_UA);
        $browser->request('GET', '/native/auth/google/start?challenge=' . $challenge);
        self::assertResponseRedirects();
    }

    public function testHttpsModeCarriesTheRegistrationHandOffAndRule3Refusals(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        // Rule 4: a new player confirms on our page, the token comes through the https callback
        $suffix = bin2hex(random_bytes(4));
        $nonce = $this->toConfirmationPage($browser, $this->begin($browser), "g-native-h4-{$suffix}", email: "native-h4+{$suffix}@gmail.com", callback: 'https');
        $browser->request('POST', '/native/auth/google/confirm?callback=https', ['_nonce' => $nonce, 'action' => 'continue']);
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::HTTPS_CALLBACK . '?token=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['token'] ?? null);
        $this->withJar($browser, 'webview');
        $result = $this->complete($browser, $query['token']);
        self::assertStringStartsWith('/register/social?token=', $result['location'] ?? '');

        // Rule 3: the refusal travels to the https callback
        $email = "native-h5+{$suffix}@example.com";
        $this->seedAccount($browser, $email);
        $state = $this->start($browser, $this->begin($browser), callback: 'https');
        $this->queueGoogleExchange("g-h5-{$suffix}", $email, emailVerified: false);
        $browser->request('GET', "/login/social/google/callback?state={$state}&code=fake-code");
        self::assertSame(
            self::HTTPS_CALLBACK . '?error=' . SocialLoginFailureReason::ProviderEmailUnverified->value . '&provider=google',
            $browser->getResponse()->headers->get('Location'),
        );
    }

    public function testTheRateLimitExitOfTheStartFollowsTheHttpsMode(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();
        $challenge = $this->begin($browser);

        // Called directly, with a key of its own: the limiter's storage outlives tests and runs
        $ip = sprintf('198.18.%d.%d', random_int(0, 255), random_int(1, 254));
        $container = self::getContainer();
        $container->get('limiter.native_auth_ip')->create($ip)->consume(100000);
        $controller = $container->get(NativeAuthStartController::class);
        $request = Request::create('/native/auth/google/start', 'GET', ['challenge' => $challenge, 'callback' => 'https'], server: [
            'HTTP_USER_AGENT' => self::BROWSER_UA,
            'REMOTE_ADDR' => $ip,
        ]);

        $response = $controller($request, 'google');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(self::HTTPS_CALLBACK . '?error=provider_error&provider=google', $response->headers->get('Location'));
    }

    /**
     * @return array<mixed>
     */
    private function jsonOf(KernelBrowser $browser): array
    {
        $body = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    public function testBeginAndCompleteAnswerOnlyTheApps(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);

        $browser->request('POST', '/native/auth/google/begin');
        self::assertResponseStatusCodeSame(404);

        $browser->request('POST', '/native/auth/complete', ['provider' => 'google', 'error' => 'provider_cancelled']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testStartNeedsAWellFormedChallengeAndAnAvailableProvider(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);

        $browser->request('GET', '/native/auth/google/start');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/native/auth/google/start?challenge=short');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/native/auth/facebook/start?challenge=' . NativeAuthBinding::challengeOf('x'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The web keeps its links; an app shows the buttons only when its shell can run the hand-off - an older app
     * without the bridge component keeps the stop-gap (no social sign-in at all).
     */
    public function testButtonsFollowTheShellsBridgeComponent(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);
        $browser = self::createClient();

        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);
        $crawler = $browser->request('GET', '/login?return=/en/marketplace');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.btn-google-signin[href^="/login/social/google"]'));
        self::assertCount(0, $crawler->filter('[data-controller~="native-social-sign-in"]'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::OLD_APP_UA);
        $crawler = $browser->request('GET', '/login');
        self::assertCount(0, $crawler->filter('a.btn-google-signin'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::APP_UA);
        $crawler = $browser->request('GET', '/login?return=/en/marketplace');
        $container = $crawler->filter('[data-controller~="native-social-sign-in"]');
        self::assertCount(1, $container);
        self::assertSame('/en/marketplace', $container->attr('data-native-social-sign-in-return-path-value'));
        $button = $crawler->filter('a.btn-google-signin');
        self::assertCount(1, $button);
        self::assertSame('#', $button->attr('href'));
        self::assertSame('google', $button->attr('data-native-social-sign-in-provider-param'));

        $crawler = $browser->request('GET', '/register');
        self::assertCount(1, $crawler->filter('[data-controller~="native-social-sign-in"] a.btn-google-signin'));
    }

    private function begin(KernelBrowser $browser, string $jar = 'webview'): string
    {
        $this->withJar($browser, $jar);
        $browser->setServerParameter('HTTP_USER_AGENT', self::APP_UA);
        $browser->request('POST', '/native/auth/google/begin');
        self::assertResponseIsSuccessful();

        $body = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsString($body['challenge'] ?? null);
        self::assertTrue(NativeAuthBinding::isChallenge($body['challenge']));

        $cookie = $browser->getCookieJar()->get('msp_native_auth');
        self::assertNotNull($cookie, 'begin must put the verifier into the WebView');
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(NativeAuthBinding::challengeOf($cookie->getValue()), $body['challenge']);
        $this->lastVerifier = $cookie->getValue();
        $this->lastBeginCallback = is_string($body['callback'] ?? null) ? $body['callback'] : null;

        return $body['challenge'];
    }

    private function start(KernelBrowser $browser, string $challenge, null|string $returnPath = null, null|string $callback = null): string
    {
        $this->withJar($browser, 'browser');
        $browser->setServerParameter('HTTP_USER_AGENT', self::BROWSER_UA);
        $browser->request('GET', '/native/auth/google/start?challenge=' . $challenge
            . ($returnPath === null ? '' : '&return=' . rawurlencode($returnPath))
            . ($callback === null ? '' : '&callback=' . $callback));
        self::assertResponseRedirects();

        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringContainsString('accounts.google.com', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);

        return $query['state'];
    }

    /**
     * start + provider + callback + our confirmation page (Continue) in the system browser; returns the token the
     * custom scheme carries
     */
    private function systemBrowserLeg(
        KernelBrowser $browser,
        string $challenge,
        string $sub,
        null|string $returnPath = null,
        null|string $email = null,
        string $webViewJar = 'webview',
    ): string {
        $nonce = $this->toConfirmationPage($browser, $challenge, $sub, $returnPath, $email);

        $browser->request('POST', '/native/auth/google/confirm', ['_nonce' => $nonce, 'action' => 'continue']);
        $token = $this->tokenFromTheScheme($browser);

        $this->withJar($browser, $webViewJar);

        return $token;
    }

    /**
     * start + provider + callback in the system browser, then the confirmation page it lands on; returns the page's
     * form nonce. Nothing in any answer up to here carries a hand-off token.
     */
    private function toConfirmationPage(
        KernelBrowser $browser,
        string $challenge,
        string $sub,
        null|string $returnPath = null,
        null|string $email = null,
        null|string $callback = null,
    ): string {
        $state = $this->start($browser, $challenge, $returnPath, $callback);

        $this->queueGoogleExchange($sub, $email ?? "whatever+{$sub}@gmail.com", emailVerified: true);
        $browser->request('GET', "/login/social/google/callback?state={$state}&code=fake-code");
        self::assertResponseStatusCodeSame(303);
        self::assertSame(
            '/native/auth/google/confirm?callback=' . ($callback ?? 'scheme'),
            $browser->getResponse()->headers->get('Location'),
            'The callback must not go to the app before the player confirms',
        );
        $this->assertNoHandOffToken($browser);

        $crawler = $browser->request('GET', '/native/auth/google/confirm');
        self::assertResponseIsSuccessful();
        $this->assertNoHandOffToken($browser);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame("frame-ancestors 'none'", $browser->getResponse()->headers->get('Content-Security-Policy'));
        self::assertCount(1, $crawler->filter('[data-testid="native-confirm-continue"]'));
        self::assertCount(1, $crawler->filter('[data-testid="native-confirm-cancel"]'));
        self::assertCount(0, $crawler->filter('script[src]'), 'No app.js / Turbo on the page: a fetch submission cannot follow the redirect to the app');

        $nonce = $crawler->filter('input[name="_nonce"]')->attr('value');
        self::assertIsString($nonce);
        self::assertNotSame('', $nonce);

        return $nonce;
    }

    private function tokenFromTheScheme(KernelBrowser $browser): string
    {
        self::assertResponseStatusCodeSame(303);
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith(NativeAuthBinding::CALLBACK_URI . '?token=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['token'] ?? null);

        return $query['token'];
    }

    private function assertNoHandOffToken(KernelBrowser $browser): void
    {
        $response = $browser->getResponse();
        self::assertStringNotContainsString('token=', (string) $response->headers->get('Location'));
        self::assertDoesNotMatchRegularExpression('/[a-f0-9]{64}/', (string) $response->getContent(), 'No hand-off token may exist before Continue');
    }

    /**
     * The form POST the native-social-sign-in controller submits. complete always answers a 303 (Turbo follows it):
     * `location` for a success, or - for a failure, which lands on /login - the message that page shows.
     *
     * @return array{location?: string, message?: string}
     */
    private function complete(
        KernelBrowser $browser,
        null|string $token,
        string $jar = 'webview',
        string $provider = 'google',
        null|string $error = null,
        null|string $return = null,
    ): array {
        $this->withJar($browser, $jar);
        $browser->setServerParameter('HTTP_USER_AGENT', self::APP_UA);

        $parameters = ['provider' => $provider];

        if ($token !== null) {
            $parameters['token'] = $token;
        }

        if ($error !== null) {
            $parameters['error'] = $error;
        }

        if ($return !== null) {
            $parameters['return'] = $return;
        }

        $browser->request('POST', '/native/auth/complete', $parameters);
        self::assertResponseStatusCodeSame(303, 'A Turbo form submission must never be answered 200');

        $location = (string) $browser->getResponse()->headers->get('Location');

        if (!str_starts_with($location, '/login')) {
            return ['location' => $location];
        }

        $this->lastFailureLocation = $location;
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        $alert = $crawler->filter('[role="alert"]:not([hidden]) > .notice.is-problem');
        self::assertCount(1, $alert, 'The login page must show why the sign-in failed');

        return ['message' => trim($alert->text())];
    }

    /**
     * Keeps one cookie jar per device context and swaps the browser's jar to the named one.
     */
    private function withJar(KernelBrowser $browser, string $name): void
    {
        $cookieJar = $browser->getCookieJar();
        $this->jars[$this->currentJar] = array_values($cookieJar->all());
        $cookieJar->clear();

        foreach ($this->jars[$name] ?? [] as $cookie) {
            $cookieJar->set($cookie);
        }

        $this->currentJar = $name;
    }

    /**
     * complete clears the verifier cookie whatever the outcome; this puts the one the last begin minted back
     */
    private function setVerifierCookieInJar(KernelBrowser $browser, string $jar): void
    {
        $this->withJar($browser, $jar);
        self::assertNotNull($this->lastVerifier);
        $browser->getCookieJar()->set(new Cookie('msp_native_auth', $this->lastVerifier, null, '/', 'localhost'));
    }

    private function assertWebViewSignedIn(KernelBrowser $browser): void
    {
        $this->withJar($browser, 'webview');
        $browser->setServerParameter('HTTP_USER_AGENT', self::APP_UA);
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
    }

    private function assertNotSignedIn(KernelBrowser $browser, string $jar): void
    {
        $this->withJar($browser, $jar);
        $browser->setServerParameter('HTTP_USER_AGENT', self::APP_UA);
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseStatusCodeSame(302);
    }

    private function assertRememberMeCookieIssued(KernelBrowser $browser): void
    {
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME' && (string) $cookie->getValue() !== '') {
                return;
            }
        }

        self::fail('The hand-off must give the WebView the always-on remember-me cookie');
    }

    private function schemeError(string $code): string
    {
        return NativeAuthBinding::CALLBACK_URI . '?error=' . $code . '&provider=google';
    }

    private function stateInvalidMessage(): string
    {
        return 'Signing in with Google took too long or was opened twice. Please try again.';
    }

    private function queueGoogleExchange(string $sub, string $email, bool $emailVerified): void
    {
        SocialLoginHttpMock::queue(
            new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'google-token', 'token_type' => 'Bearer', 'expires_in' => 3600], JSON_THROW_ON_ERROR)),
            new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode(['sub' => $sub, 'email' => $email, 'email_verified' => $emailVerified, 'name' => 'Google User'], JSON_THROW_ON_ERROR)),
        );
    }

    private function seedAccount(KernelBrowser $browser, string $email): UserAccount
    {
        $userId = 'msp|' . Uuid::uuid7()->toString();
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->markEmailVerified(TestClock::now());
        $userAccount->changePassword('hash');

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist(new Player(Uuid::uuid7(), 'NS' . bin2hex(random_bytes(3)), $userId, null, TestClock::now()));
        $entityManager->flush();

        return $userAccount;
    }

    private function seedIdentity(KernelBrowser $browser, UserAccount $userAccount, string $providerUserId): void
    {
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new OauthIdentity(
            id: Uuid::uuid7(),
            userAccount: $userAccount,
            provider: OauthProvider::Google,
            providerUserId: $providerUserId,
            emailAtLink: $userAccount->email,
            linkedAt: TestClock::now(),
        ));
        $entityManager->flush();
    }
}
