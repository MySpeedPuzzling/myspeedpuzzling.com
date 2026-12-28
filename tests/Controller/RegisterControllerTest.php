<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\ScriptedDnsRecordLookup;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Registration (issue #147).
 *
 * Emails are randomized per test: the registration rate limiter's cache is not
 * rolled back between tests or runs (DAMA only wraps the database).
 */
final class RegisterControllerTest extends WebTestCase
{
    public function testRegistrationCreatesAccountAndPlayerAndSignsTheUserIn(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.happy');

        $this->submitRegistration($browser, $email, 'a-properly-long-passphrase');

        self::assertResponseRedirects('/welcome');

        // The whole point of naming the authenticator in Security::login(): the `main`
        // firewall carries several of them, and an unnamed call throws
        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);
        self::assertInstanceOf(UserAccount::class, $token->getUser());

        $userId = $token->getUserIdentifier();
        self::assertStringStartsWith('msp|', $userId);

        $userAccount = $browser->getContainer()->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($userAccount);
        self::assertSame($email, $userAccount->email);
        self::assertFalse($userAccount->legacyAuth0);
        self::assertNull($userAccount->emailVerifiedAt);

        $player = $browser->getContainer()->get(PlayerRepository::class)->findByUserId($userId);
        self::assertNotNull($player);
        self::assertFalse($player->newsletterEnabled, 'No newsletter without the ticked box');
        self::assertSame(ClientDevice::WebComputer, $player->registeredFrom);

        // The verification mail goes out - and carries nothing but the verification link
        $messages = self::getMailerMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(Email::class, $messages[0]);

        $body = (string) $messages[0]->getHtmlBody();
        self::assertStringContainsString('/verify-email?token=', $body);
        self::assertStringNotContainsString('/login-link', $body);
    }

    public function testRegistrationWithoutAgreeingToTheTermsIsRefused(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.noterms');

        $crawler = $this->submitRegistration($browser, $email, 'a-properly-long-passphrase', terms: false);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('please agree to the Terms of service', $crawler->filter('form')->text());
        self::assertNull($browser->getContainer()->get(UserAccountRepository::class)->findByEmail($email));
    }

    public function testAnAddressWhoseDomainAcceptsNoMailIsRefused(): void
    {
        $browser = self::createClient();
        // A null MX (RFC 7505): the domain says it takes no mail
        ScriptedDnsRecordLookup::script('no-mail.test', DNS_MX, [['pri' => 0, 'target' => '']]);
        $email = 'register.nomail.' . bin2hex(random_bytes(4)) . '@no-mail.test';

        $crawler = $this->submitRegistration($browser, $email, 'a-properly-long-passphrase');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('no-mail.test does not accept e-mails', $crawler->filter('form')->text());
        self::assertNull($browser->getContainer()->get(UserAccountRepository::class)->findByEmail($email));
        self::assertCount(0, self::getMailerMessages());
    }

    public function testTickedNewsletterBoxSubscribesTheNewPlayer(): void
    {
        $browser = self::createClient();

        $this->submitRegistration($browser, $this->randomEmail('register.newsletter'), 'a-properly-long-passphrase', newsletter: true);

        self::assertResponseRedirects('/welcome');

        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);
        $player = $browser->getContainer()->get(PlayerRepository::class)->findByUserId($token->getUserIdentifier());
        self::assertNotNull($player);
        self::assertTrue($player->newsletterEnabled);
    }

    /**
     * Security::login() only runs the always-on remember-me when it is handed
     * a RememberMeBadge - without it a fresh sign-up lost its session with the
     * browser, while every later password sign-in stayed for 30 days.
     */
    public function testRegistrationIssuesTheRememberMeCookie(): void
    {
        $browser = self::createClient();

        $this->submitRegistration($browser, $this->randomEmail('register.remember'), 'a-properly-long-passphrase');

        self::assertResponseRedirects('/welcome');

        $rememberMe = null;

        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'REMEMBERME') {
                $rememberMe = $cookie;
            }
        }

        self::assertNotNull($rememberMe, 'A new account must be remembered like any other sign-in');
        self::assertNotSame('', (string) $rememberMe->getValue());
        // Real time: remember-me mints its expiry with time() and the browser judges it on its own clock
        // @phpstan-ignore clock.systemTime (the REMEMBERME cookie's expiry: remember-me mints it with time, the browser judges it on its own clock)
        self::assertGreaterThan(time() + 86400, $rememberMe->getExpiresTime());
    }

    public function testWelcomeScreenNamesTheAddressTheVerificationWentTo(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.welcome');

        $this->submitRegistration($browser, $email, 'a-properly-long-passphrase');
        $crawler = $browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($email, $crawler->filter('main')->text());
    }

    public function testNameGivenAtRegistrationIsOnThePlayerAndGreetsThemOnTheWelcomeScreen(): void
    {
        $browser = self::createClient();

        $this->submitRegistration($browser, $this->randomEmail('register.named'), 'a-properly-long-passphrase', 'Jane Puzzler');
        $crawler = $browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Welcome, Jane Puzzler!', $crawler->filter('h1')->text());

        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);

        $player = $browser->getContainer()->get(PlayerRepository::class)->findByUserId($token->getUserIdentifier());
        self::assertNotNull($player);
        self::assertSame('Jane Puzzler', $player->name);
    }

    public function testWelcomeScreenOffersTheFirstThingsToDo(): void
    {
        $browser = self::createClient();

        $this->submitRegistration($browser, $this->randomEmail('register.choices'), 'a-properly-long-passphrase');
        $crawler = $browser->followRedirect();

        $links = $crawler->filter('main a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));

        self::assertContains('/en/puzzle-add', $links);
        self::assertContains('/en/stopwatch', $links);
        self::assertContains('/en/finish-profile', $links);
        self::assertContains('/en/getting-started', $links);
        self::assertContains('/en/hub', $links);
    }

    public function testAddressAlreadyOnAUserAccountIsRefused(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.taken');

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(
            new UserAccount(Uuid::uuid7(), 'msp|' . bin2hex(random_bytes(4)), $email, TestClock::now()),
        );
        $entityManager->flush();

        $crawler = $this->submitRegistration($browser, strtoupper($email), 'a-properly-long-passphrase');

        // 422, not 200: Turbo Drive discards a 200 answer to a form submission and the error with it
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('already has an account', $crawler->filter('form')->text());

        // The error is the way in: links, not prose about buttons to find
        $error = $crawler->filter('form .invalid-feedback');
        self::assertCount(1, $error->filter('a[href="/login"]'));
        self::assertCount(1, $error->filter('a[href="/login-link"]'));
    }

    #[TestWith(['MySpeedPuzzling iOS/1.3.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button]'])]
    #[TestWith(['MySpeedPuzzling Android/1.4.0; Hotwire Native Android; Turbo Native Android; bridge-components: [button overlay sheet-windows]'])]
    public function testInTheAppsTheTermsOpenInAWindowOverTheForm(string $userAgent): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);

        $label = $browser->request('GET', '/register')->filter('label[for="registration_form_termsAccepted"]');

        self::assertStringStartsWith('I agree to the Terms of service and the Privacy policy.', trim($label->text()));
        self::assertSame(['/en/terms-of-service', '/en/privacy-policy'], $label->filter('a[data-turbo-frame="modal-frame"]')->extract(['href']));
        self::assertCount(0, $label->filter('a[target]'));

        $browser->request('GET', '/en/terms-of-service', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'turbo-frame#modal-frame [data-modal-scrollable] .modal-header [data-bs-dismiss="modal"]');
        self::assertSelectorTextSame('.modal-title', 'Terms of service');
        // To the privacy policy in the same window
        self::assertSelectorExists('.modal-body a[href="/en/privacy-policy"]:not([target]):not([data-turbo-frame])');
    }

    /** A window in its sheet cannot be scrolled: the text stays a screen of its own */
    public function testInAnOlderAndroidAppTheTermsOpenAsAScreen(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.3.1; Hotwire Native Android; Turbo Native Android; bridge-components: [button overlay]']);

        $label = $browser->request('GET', '/register')->filter('label[for="registration_form_termsAccepted"]');

        self::assertSame(['/en/terms-of-service', '/en/privacy-policy'], $label->filter('a[target="_blank"]')->extract(['href']));
        self::assertCount(0, $label->filter('a[data-turbo-frame]'));
    }

    /**
     * docs/features/auth-ux-redesign.md §4.2: required fields first, the
     * optional name last, "optional" beside its name, the password rule
     * before typing, a show/hide toggle, no autofocus on arrival.
     */
    public function testFormPutsTheOptionalNameLastAndHelpsBeforeTyping(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/register?return=/en/puzzle');

        $fields = $crawler->filter('form[name="registration_form"] input:not([type="hidden"])')->each(
            static fn (Crawler $input): string => (string) $input->attr('name'),
        );
        self::assertSame(['registration_form[email]', 'registration_form[plainPassword]', 'registration_form[name]', 'registration_form[termsAccepted]', 'registration_form[newsletter]'], $fields);

        // The terms are required and linked (new tab, so the filled-in form stays); the newsletter's legal
        // basis is consent - a pre-ticked box would not be one
        self::assertSame('required', $crawler->filter('#registration_form_termsAccepted')->attr('required'));
        $termsLabel = $crawler->filter('label[for="registration_form_termsAccepted"]');
        self::assertCount(1, $termsLabel->filter('a[href="/en/terms-of-service"][target="_blank"]'));
        self::assertCount(1, $termsLabel->filter('a[href="/en/privacy-policy"][target="_blank"]'));
        self::assertNull($crawler->filter('#registration_form_newsletter')->attr('checked'));

        self::assertSame('* Please fill in', trim($crawler->filter('form[name="registration_form"] .field-legend')->text()));
        self::assertSame('Your name optional', trim($crawler->filter('label[for="registration_form_name"]')->text()));
        self::assertStringContainsString('At least 8 characters.', $crawler->filter('#registration_form_plainPassword_help')->text());
        self::assertSame('new-password', $crawler->filter('#registration_form_plainPassword')->attr('autocomplete'));
        self::assertSame('8', $crawler->filter('#registration_form_plainPassword')->attr('minlength'));
        self::assertSame('registration_form_plainPassword', $crawler->filter('button.password-toggle')->attr('aria-controls'));
        self::assertCount(0, $crawler->filter('form[name="registration_form"] [autofocus]'));

        // "Already have an account? Sign in" under the heading keeps the destination
        self::assertSame('/login?return=/en/puzzle', $crawler->filter('.auth-crosslink a')->attr('href'));
    }

    /**
     * user_account.email is the single source of truth: a player row without an account
     * (an Auth0-era leftover) has no e-mail at all, so it reserves no address - only
     * another ACCOUNT can hold one.
     */
    public function testALegacyPlayerWithoutAnAccountReservesNoAddress(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.legacy');

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $legacyPlayer = new Player(
            Uuid::uuid7(),
            'RGST' . bin2hex(random_bytes(2)),
            'auth0|' . bin2hex(random_bytes(4)),
            null,
            TestClock::now(),
        );
        $entityManager->persist($legacyPlayer);
        $entityManager->flush();

        $this->submitRegistration($browser, $email, 'a-properly-long-passphrase');

        self::assertResponseRedirects();

        $userAccount = $browser->getContainer()->get(UserAccountRepository::class)->findByEmail($email);
        self::assertNotNull($userAccount);

        $player = $browser->getContainer()->get(PlayerRepository::class)->findByUserId($userAccount->userId);
        self::assertNotNull($player);
        self::assertNotSame($legacyPlayer->id->toString(), $player->id->toString());
    }

    public function testWeakPasswordIsRefusedBeforeAnythingIsCreated(): void
    {
        $browser = self::createClient();
        $email = $this->randomEmail('register.weak');

        $this->submitRegistration($browser, $email, 'short');

        // 422, not 200: Turbo Drive discards a 200 answer to a form submission and the error with it
        self::assertResponseStatusCodeSame(422);
        self::assertNull($browser->getContainer()->get(UserAccountRepository::class)->findByEmail($email));
    }

    public function testRegistrationPageStartsNoSessionAndStaysOutOfSharedCaches(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/register');

        // #164: an anonymous GET may not start a session or set a cookie. The form's
        // CSRF token id ('submit') is in stateless_token_ids, so rendering it does not
        // reach for the session
        self::assertSame([], $browser->getResponse()->headers->getCookies());

        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    public function testPageIsRenderedInTheBrowserLanguage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/register', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
    }

    /**
     * The form has novalidate: the browser's own "Fill out this field" bubble is in the browser's
     * language and looks different everywhere - the server answers, translated, under each field
     */
    public function testEmptySubmitIsAnsweredUnderEachFieldByTheServer(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/register?method=email');
        self::assertCount(1, $crawler->filter('form[name="registration_form"][novalidate]'));

        $crawler = $this->submitRegistration($browser, '', '', terms: false);

        self::assertResponseStatusCodeSame(422);
        $form = $crawler->filter('form[name="registration_form"]')->text();
        self::assertStringContainsString('Enter your email address.', $form);
        self::assertStringContainsString('Enter a password.', $form);
        self::assertStringContainsString('please agree to the Terms of service', $form);

        $this->submitRegistration($browser, 'not-an-address', 'short');
        $form = $browser->getCrawler()->filter('form[name="registration_form"]')->text();
        self::assertStringContainsString('Enter a valid email address, like name@example.com.', $form);
        self::assertStringContainsString('Use at least 8 characters.', $form);
    }

    /**
     * A sign-up that did not work out comes back to the form, still on the way to where the visitor was heading
     */
    public function testASignUpThatFailedKeepsWhereTheVisitorWasHeading(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $claim = '/en/claim/UnknownTokenHereAbc222';
        $submit = function (string $ip, string $name) use ($browser, $claim): void {
            $browser->setServerParameter('REMOTE_ADDR', $ip);
            $form = $browser->request('GET', '/register?method=email&return=' . $claim)->selectButton('Create account')->form();
            $browser->submit($form, [
                $form->getName() . '[name]' => $name,
                $form->getName() . '[email]' => $this->randomEmail('register.failed'),
                $form->getName() . '[plainPassword]' => 'a-properly-long-passphrase',
                $form->getName() . '[termsAccepted]' => '1',
            ]);
        };
        $ip = sprintf('203.0.113.%d', random_int(1, 254));

        // The sign-up itself breaks
        self::getContainer()->get(Connection::class)->executeStatement('ALTER TABLE user_account RENAME TO user_account_gone');
        $submit($ip, 'Jane Doe');
        self::assertResponseRedirects('/register?method=email&return=' . $claim);

        // Too many attempts from one address
        $limit = self::getContainer()->get('limiter.registration_ip');
        $limiter = $limit->create($ip);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
        $submit($ip, 'Jane Doe');
        self::assertResponseRedirects('/register?method=email&return=' . $claim);
    }

    private function submitRegistration(KernelBrowser $browser, string $email, string $password, string $name = '', bool $newsletter = false, bool $terms = true): Crawler
    {
        // A fresh client IP per submit: registration is throttled per IP and the
        // limiter's cache is not rolled back between tests or runs (DAMA only wraps
        // the database), so a shared 127.0.0.1 would starve later tests
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));

        $crawler = $browser->request('GET', '/register');
        $form = $crawler->selectButton('Create account')->form();

        foreach (['newsletter' => $newsletter, 'termsAccepted' => $terms] as $field => $ticked) {
            $checkbox = $form[$form->getName() . '[' . $field . ']'];
            self::assertInstanceOf(ChoiceFormField::class, $checkbox);

            if ($ticked) {
                $checkbox->tick();
            }
        }

        return $browser->submit($form, [
            $form->getName() . '[name]' => $name,
            $form->getName() . '[email]' => $email,
            $form->getName() . '[plainPassword]' => $password,
        ]);
    }

    private function randomEmail(string $prefix): string
    {
        return sprintf('%s+%s@example.com', $prefix, bin2hex(random_bytes(4)));
    }
}
