<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LoginLinkRequest;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Security\SignInLinkPasswordPrompt;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The magic sign-in link (D6/D18, issue #147): the rescue for everybody whose
 * password manager filed the credential under the old Auth0 domain, or who has
 * no usable password at all. What has to hold: the link signs the right person in, works exactly
 * once, and every way of failing looks the same from the outside.
 *
 * Emails are randomized per run - the sign-in link rate limiter's cache is not
 * rolled back between tests or runs (DAMA only wraps the database).
 */
final class SignInLinkTest extends WebTestCase
{
    private int $emailsSeen = 0;

    public function testRequestedLinkSignsTheUserInAndIsBookedAsSingleUse(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin1', 'signin.one');

        $this->requestSignInLink($browser, $email);

        self::assertResponseRedirects('/login-link/sent', 303);

        $signInUrl = $this->lastSignInLinkUrl();
        self::assertStringContainsString('/login-link/check', $signInUrl);

        $this->followSignInLink($browser, $signInUrl);

        // Native (non-legacy) account: straight to the profile, no password prompt
        self::assertResponseRedirects('/en/my-profile');

        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);
        self::assertInstanceOf(UserAccount::class, $token->getUser());
        self::assertSame('msp|signin1', $token->getUserIdentifier());

        $loginLinkRequest = $this->reloadLoginLinkRequest($browser, $signInUrl);
        self::assertNotNull($loginLinkRequest);
        self::assertTrue($loginLinkRequest->isConsumed());
    }

    public function testOpeningTheLinkDoesNotSignInOrConsumeIt(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin8', 'signin.eight');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        // Mail providers fetch delivered links (Outlook Safe Links does it at the
        // moment of the click, from Microsoft's servers). That fetch is a plain GET
        // and must neither sign anybody in nor use up the single-use link.
        foreach (['HEAD', 'GET', 'GET'] as $method) {
            $browser->request($method, $signInUrl);

            self::assertResponseIsSuccessful();
            self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
        }

        $loginLinkRequest = $this->reloadLoginLinkRequest($browser, $signInUrl);
        self::assertNotNull($loginLinkRequest);
        self::assertFalse($loginLinkRequest->isConsumed());

        // The page answers in the negotiated language and, like every auth page,
        // stays out of shared caches
        $crawler = $browser->request('GET', $signInUrl, [], [], ['HTTP_ACCEPT_LANGUAGE' => 'de-CH,de;q=0.9']);
        self::assertSelectorTextContains('button[type="submit"]', 'Jetzt anmelden');
        // A browser submits the form on its own, so for a person nothing changed
        self::assertStringContainsString("getElementById('sign-in-link-check-form').submit()", (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // The reader's click on the button is what signs in
        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

        self::assertResponseRedirects('/en/my-profile');
        self::assertNotNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testLinkConsumedMomentsAgoStillSignsIn(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin9', 'signin.nine');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        // A scanner that did submit the form got there 20 seconds ago
        $firstUse = TestClock::now()->modify('-20 seconds');
        $this->markConsumed($browser, $signInUrl, $firstUse);

        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/en/my-profile');
        self::assertNotNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());

        // The window is measured from the first use and does not slide
        $loginLinkRequest = $this->reloadLoginLinkRequest($browser, $signInUrl);
        self::assertNotNull($loginLinkRequest);
        self::assertNotNull($loginLinkRequest->consumedAt);
        self::assertSame($firstUse->getTimestamp(), $loginLinkRequest->consumedAt->getTimestamp());
    }

    public function testLinkConsumedBeforeTheGraceWindowIsRejected(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin10', 'signin.ten');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        $this->markConsumed($browser, $signInUrl, TestClock::now()->modify('-2 minutes'));

        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testLinkWithMissingParametersSendsBackForAFreshOne(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/login-link/check');
        self::assertResponseRedirects('/login-link');

        $browser->request('GET', '/login-link/check?user=msp%7Csomeone&expires=1');
        self::assertResponseRedirects('/login-link');

        // A POST that the firewall did not claim (no link parameters at all)
        $browser->request('POST', '/login-link/check');
        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testTheSameLinkCannotBeUsedTwice(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin2', 'signin.two');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        $this->followSignInLink($browser, $signInUrl);
        self::assertResponseRedirects('/en/my-profile');

        // Somebody replaying the link later (forwarded mail, shared device, proxy log)
        // - later than the scanner grace window, which is the only tolerated re-use
        $this->markConsumed($browser, $signInUrl, TestClock::now()->modify('-2 minutes'));
        $browser->getCookieJar()->clear();
        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * The grace window keeps a used link working for a minute (scanners, the apps re-requesting a tapped link). A
     * sign-out ends it: a held copy of the link's POST must not sign the player straight back in.
     */
    public function testASignOutEndsTheGraceWindowOfAUsedLink(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin12', 'signin.twelve');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        $this->followSignInLink($browser, $signInUrl);
        self::assertResponseRedirects('/en/my-profile');

        $browser->request('GET', '/logout');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());

        // Seconds later, well inside the grace window
        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    /**
     * The link is signed with the sign-out generation: after a sign-out, a link requested afterwards must work.
     */
    public function testALinkRequestedAfterASignOutSignsIn(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin-sign-out', 'signin.signout');

        $this->requestSignInLink($browser, $email);
        $this->followSignInLink($browser, $this->lastSignInLinkUrl());
        self::assertResponseRedirects('/en/my-profile');
        $browser->request('GET', '/logout');

        $this->requestSignInLink($browser, $email);
        $this->followSignInLink($browser, $this->lastSignInLinkUrl());

        self::assertResponseRedirects('/en/my-profile');
        self::assertSame('msp|signin-sign-out', $browser->getContainer()->get(TokenStorageInterface::class)->getToken()?->getUserIdentifier());

        // ... and so does the remember-me cookie that sign-in minted
        $rememberMe = $browser->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($rememberMe);
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($rememberMe);
        $browser->request('GET', '/en/puzzle');
        // PHPStan keeps getToken() narrowed to non-null from the sign-in above; a null here fails the test as well
        self::assertSame('msp|signin-sign-out', $browser->getContainer()->get(TokenStorageInterface::class)->getToken()->getUserIdentifier());
    }

    public function testLinkWithoutABookedRequestIsRejected(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin3', 'signin.three');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        // Correct signature, but no consumption row - garbage collected, or a link
        // signed by something that is not our issuing path
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQuery('DELETE FROM ' . LoginLinkRequest::class)->execute();

        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testTamperedSignatureIsRejectedTheSameWay(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin4', 'signin.four');

        $this->requestSignInLink($browser, $email);
        $signInUrl = $this->lastSignInLinkUrl();

        $this->followSignInLink($browser, str_replace('hash=', 'hash=x', $signInUrl));

        self::assertResponseRedirects('/login-link');
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());

        // A rejected attempt must not burn the real link
        $loginLinkRequest = $this->reloadLoginLinkRequest($browser, $signInUrl);
        self::assertNotNull($loginLinkRequest);
        self::assertFalse($loginLinkRequest->isConsumed());
    }

    public function testUnknownAddressAnswersIdenticallyAndSendsNothing(): void
    {
        $browser = self::createClient();

        $this->requestSignInLink($browser, sprintf('nobody+%s@example.com', bin2hex(random_bytes(4))));

        // Anti-enumeration: same redirect, same screen, no mail
        self::assertResponseRedirects('/login-link/sent', 303);
        self::assertCount(0, self::getMailerMessages());
    }

    public function testCheckYourEmailScreenIsTheSameForKnownAndUnknownAddresses(): void
    {
        $browser = self::createClient();
        $known = $this->seedAccount($browser, 'msp|signin11', 'signin.eleven');
        $unknown = sprintf('nobody+%s@example.com', bin2hex(random_bytes(4)));

        $screens = [];

        foreach ([$known, $unknown] as $email) {
            $this->requestSignInLink($browser, $email);
            $crawler = $browser->followRedirect();

            self::assertResponseIsSuccessful();
            self::assertSame($email, trim($crawler->filter('.auth-sent-email')->text()));
            // Resend posts the same address back, behind the countdown
            self::assertSame($email, $crawler->filter('form[action="/login-link"] input[name="email"]')->attr('value'));
            self::assertSame('1', $crawler->filter('form[action="/login-link"] input[name="resend"]')->attr('value'));
            self::assertSame('resend-countdown', $crawler->filter('form[action="/login-link"]')->attr('data-controller'));
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

            $screens[] = str_replace($email, '', $crawler->filter('main')->text());
        }

        self::assertSame($screens[0], $screens[1]);
    }

    public function testCheckYourEmailScreenHasNoWebmailButtonForICloud(): void
    {
        $browser = self::createClient();

        $this->requestSignInLink($browser, sprintf('someone.%s@icloud.com', bin2hex(random_bytes(4))));
        $crawler = $browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href*="icloud.com"]'));
        self::assertCount(0, $crawler->filter('main a[target="_blank"]'));
    }

    public function testCheckYourEmailScreenOffersTheWebmailAndSurvivesAReload(): void
    {
        $browser = self::createClient();

        $this->requestSignInLink($browser, sprintf('someone.%s@gmail.com', bin2hex(random_bytes(4))));
        $crawler = $browser->followRedirect();

        $webmail = $crawler->filter('a[href="https://mail.google.com/"]');
        self::assertCount(1, $webmail);
        self::assertSame('_blank', $webmail->attr('target'));
        self::assertStringContainsString('noopener', (string) $webmail->attr('rel'));
        // Desktop-only (hidden on coarse pointers by CSS) and secondary: the code
        // form keeps the one primary action
        $classes = explode(' ', (string) $webmail->attr('class'));
        self::assertContains('auth-webmail-link', $classes);
        self::assertContains('btn-outline-primary', $classes);
        self::assertNotContains('btn-primary', $classes);

        // The address is never in the URL; a reload (switching to the mail app for
        // the code may cause one) shows the pending sign-in again, without the
        // one-off "we sent a new one" line
        $crawler = $browser->request('GET', '/login-link/sent');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="code"]'));
        self::assertCount(0, $crawler->filter('.notice.is-done'));
    }

    public function testDirectVisitToTheSentScreenGoesBackToTheForm(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/login-link/sent');

        self::assertResponseRedirects('/login-link', 303);
        // Asking for the flash must not start a session for an anonymous visitor
        self::assertSame([], $browser->getResponse()->headers->getCookies());
    }

    public function testResendSaysSoAndSendsAnotherLink(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin12', 'signin.twelve');

        $this->requestSignInLink($browser, $email, ['resend' => '1']);
        self::assertCount(1, self::getMailerMessages());

        $crawler = $browser->followRedirect();
        self::assertSame('We sent a new code. The old one no longer works here.', trim($crawler->filter('[role="status"] > .notice.is-done')->text()));
    }

    public function testEmptyOrInvalidAddressIsAnsweredWith422AndAFieldError(): void
    {
        $browser = self::createClient();

        foreach (['' => 'Enter your email address.', 'not-an-email' => 'Enter a valid email address'] as $email => $message) {
            $crawler = $this->requestSignInLink($browser, (string) $email);

            // Turbo Drive drops a 200 answer to a form POST: failures are 422
            self::assertResponseStatusCodeSame(422);
            $field = $crawler->filter('#sign-in-link-email');
            self::assertSame('true', $field->attr('aria-invalid'));
            self::assertSame('sign-in-link-email-error', $field->attr('aria-describedby'));
            self::assertStringContainsString($message, $crawler->filter('#sign-in-link-email-error')->text());
        }

        self::assertCount(0, self::getMailerMessages());
    }

    public function testTheLinkLandsWhereTheVisitorWasHeaded(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin13', 'signin.thirteen');

        // /login?return=... -> "Email me a sign-in link instead" keeps it
        $crawler = $browser->request('GET', '/login?return=/en/puzzle');
        $linkPage = $crawler->filter('a[href^="/login-link?return="]')->attr('href');
        self::assertSame('/login-link?return=/en/puzzle', $linkPage);

        $crawler = $browser->request('GET', $linkPage);
        self::assertSame('/en/puzzle', $crawler->filter('form[action="/login-link"] input[name="return"]')->attr('value'));

        $this->requestSignInLink($browser, $email, ['return' => '/en/puzzle']);
        self::assertResponseRedirects('/login-link/sent?return=/en/puzzle', 303);

        $signInUrl = $this->lastSignInLinkUrl();
        // Booked with the link's row, not carried in the signed URL
        self::assertStringNotContainsString('return', $signInUrl);

        $this->followSignInLink($browser, $signInUrl);

        self::assertResponseRedirects('/en/puzzle');
        self::assertNotNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
    }

    public function testAHostileReturnIsIgnored(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'msp|signin14', 'signin.fourteen');

        $this->requestSignInLink($browser, $email, ['return' => '//evil.example/phish']);
        self::assertResponseRedirects('/login-link/sent', 303);

        $this->followSignInLink($browser, $this->lastSignInLinkUrl());

        self::assertResponseRedirects('/en/my-profile');
    }

    public function testRequestPageStaysSessionFreeAndOutOfSharedCaches(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/login-link');

        self::assertResponseIsSuccessful();
        self::assertSame([], $browser->getResponse()->headers->getCookies());

        // Answers in six languages on one URL (Accept-Language), so it must never
        // be shared-cached - and #164 must not mark it public either
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringContainsString('Accept-Language', (string) $browser->getResponse()->headers->get('Vary'));
    }

    public function testLegacyAccountIsOfferedThePasswordPromptExactlyOnce(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $email = $this->seedAccount($browser, 'auth0|signin5', 'signin.five', legacyAuth0: true);

        $this->requestSignInLink($browser, $email);
        $this->followSignInLink($browser, $this->lastSignInLinkUrl());

        // UX funnel §5: users who came from Auth0 get the one-time offer to store a
        // password their manager will file under myspeedpuzzling.com
        self::assertResponseRedirects('/set-password');

        $crawler = $browser->request('GET', '/set-password');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="set_password_form"]')->form();
        $form['set_password_form[plainPassword]'] = 'quite-a-long-fresh-password';
        $browser->submit($form);

        self::assertResponseRedirects('/en/my-profile');

        $password = $this->reloadAccountPassword($browser, 'auth0|signin5');
        self::assertNotNull($password);
        self::assertStringStartsWith('$argon2id$', $password);
        self::assertTrue(password_verify('quite-a-long-fresh-password', $password));

        // Offered once: the prompt is not a standing "set a password without the old
        // one" door once its session flag is consumed
        $browser->request('GET', '/set-password');
        self::assertResponseRedirects('/en/my-profile');
    }

    public function testSkippingThePromptKeepsTheOldPassword(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'auth0|signin6', 'signin.six', legacyAuth0: true);

        $this->requestSignInLink($browser, $email);
        $this->followSignInLink($browser, $this->lastSignInLinkUrl());
        self::assertResponseRedirects('/set-password');

        $browser->request('GET', '/set-password?skip=1');

        self::assertResponseRedirects('/en/my-profile');
        self::assertNull($this->reloadAccountPassword($browser, 'auth0|signin6'));
        self::assertNull($browser->getRequest()->getSession()->get(SignInLinkPasswordPrompt::SESSION_KEY));
    }

    public function testPasswordPromptIsUnreachableWithoutAFreshLinkLogin(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'auth0|signin7', 'signin.seven', legacyAuth0: true);

        $this->requestSignInLink($browser, $email);
        $this->followSignInLink($browser, $this->lastSignInLinkUrl());

        // Consume the one-time flag, then come back as a plain logged-in user
        $browser->request('GET', '/set-password?skip=1');

        $browser->request('POST', '/set-password', [
            'set_password_form' => [
                'plainPassword' => 'another-long-password-attempt',
                '_token' => 'csrf-token',
            ],
        ], [], ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects('/en/my-profile');
        self::assertNull($this->reloadAccountPassword($browser, 'auth0|signin7'));
    }

    /**
     * @param array<string, string> $extra
     */
    private function requestSignInLink(KernelBrowser $browser, string $email, array $extra = []): Crawler
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));

        return $browser->request('POST', '/login-link', [
            'email' => $email,
            // Stateless CSRF: the rendered token value is the cookie name itself
            '_token' => 'csrf-token',
            ...$extra,
        ], [], [
            // Stateless CSRF validates same-origin requests via the Origin header -
            // BrowserKit does not send one on its own
            'HTTP_ORIGIN' => 'http://localhost',
        ]);
    }

    /**
     * What a person does with the emailed link: open it (GET renders the "Sign me
     * in" page, nothing else happens) and press the button (the POST that the
     * login_link authenticator claims).
     */
    private function followSignInLink(KernelBrowser $browser, string $signInUrl): void
    {
        $crawler = $browser->request('GET', $signInUrl);

        self::assertResponseIsSuccessful();
        self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());

        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
    }

    private function lastSignInLinkUrl(): string
    {
        // Since Symfony 8.2 the mail assertions see every request of a test: exactly one new e-mail since the last link
        $messages = self::getMailerMessages();
        self::assertCount($this->emailsSeen + 1, $messages);
        $this->emailsSeen = count($messages);

        $message = $messages[count($messages) - 1] ?? null;
        self::assertInstanceOf(Email::class, $message);

        // The rendered body, not toString() - quoted-printable would mangle the signature
        $body = (string) $message->getHtmlBody();

        self::assertSame(
            1,
            preg_match('#(https?://[^"\s]*/login-link/check\?[^"\s]+)#', $body, $matches),
            'The sign-in link email must contain a check URL',
        );

        return html_entity_decode($matches[1]);
    }

    private function seedAccount(
        KernelBrowser $browser,
        string $userId,
        string $emailPrefix,
        bool $legacyAuth0 = false,
    ): string {
        $email = sprintf('%s+%s@example.com', $emailPrefix, bin2hex(random_bytes(4)));
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());

        if ($legacyAuth0) {
            // Imported account whose hash never made it into the export: exactly the
            // cohort the sign-in link exists for
            $userAccount->applyAuth0Import($email, null, true, TestClock::now());
        }

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->flush();

        return $email;
    }

    private function markConsumed(KernelBrowser $browser, string $signInUrl, DateTimeImmutable $consumedAt): void
    {
        $loginLinkRequest = $this->reloadLoginLinkRequest($browser, $signInUrl);
        self::assertNotNull($loginLinkRequest);

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQueryBuilder()
            ->update(LoginLinkRequest::class, 'l')
            ->set('l.consumedAt', ':consumedAt')
            ->where('l.id = :id')
            ->setParameter('consumedAt', $consumedAt)
            ->setParameter('id', $loginLinkRequest->id)
            ->getQuery()
            ->execute();
        $entityManager->clear();
    }

    private function reloadLoginLinkRequest(KernelBrowser $browser, string $signInUrl): null|LoginLinkRequest
    {
        $query = (string) parse_url($signInUrl, PHP_URL_QUERY);
        parse_str($query, $parameters);
        $hash = $parameters['hash'];
        self::assertIsString($hash);

        $container = $browser->getContainer();
        $container->get(EntityManagerInterface::class)->clear();

        return $container->get(EntityManagerInterface::class)
            ->getRepository(LoginLinkRequest::class)
            ->findOneBy(['hashedToken' => LoginLinkRequest::hashToken($hash)]);
    }

    private function reloadAccountPassword(KernelBrowser $browser, string $userId): null|string
    {
        $container = $browser->getContainer();
        $container->get(EntityManagerInterface::class)->clear();

        $userAccount = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($userAccount);

        return $userAccount->password;
    }
}
