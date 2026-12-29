<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\TwoFactor;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\ResetTwoFactor;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCrypto;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;

/**
 * Two-factor sign-in (docs/features/auth-hardening/two-factor.md) as a player and as an admin meet it
 */
final class TwoFactorTest extends WebTestCase
{
    private const string SETTINGS = '/en/settings/security/two-factor';
    private const string ADMIN_PAGE = '/admin/vouchers?page=1';
    private const string PASSWORD = 'two-factor-test-password';

    protected function setUp(): void
    {
        $_SERVER['TWO_FACTOR_ENABLED'] = $_ENV['TWO_FACTOR_ENABLED'] = '1';
    }

    protected function tearDown(): void
    {
        $_SERVER['TWO_FACTOR_ENABLED'] = $_ENV['TWO_FACTOR_ENABLED'] = '0';

        parent::tearDown();
    }

    public function testAPlayerTurnsItOnAndANewDeviceAsksForACode(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        $this->givePassword($browser);

        $row = $browser->request('GET', '/en/settings/security')->filter('[data-testid="settings-two-factor"]');
        self::assertStringContainsString('Off', $row->text());
        self::assertSame(self::SETTINGS, $row->attr('href'));

        $crawler = $browser->request('GET', self::SETTINGS);
        $secret = $this->secretOn($crawler);
        self::assertSame($secret, $crawler->filter('[data-controller="copy-link"]')->attr('data-copy-link-url-value'));
        self::assertCount(1, $crawler->filter('form.keyboard-keep #two-factor-code'), 'The iOS app keeps it above the keyboard');

        // Somebody at an open session does not know the password; a wrong code changes nothing on the page either
        $this->submit($browser, $crawler, 'Turn on', ['current_password' => 'nope', 'code' => $this->codeOf($secret)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#two-factor-password-error');
        $this->submit($browser, $browser->getCrawler(), 'Turn on', ['current_password' => self::PASSWORD, 'code' => '000000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#two-factor-code-error');
        self::assertSame($secret, $this->secretOn($browser->getCrawler()));

        $this->submit($browser, $browser->getCrawler(), 'Turn on', ['current_password' => self::PASSWORD, 'code' => $this->codeOf($secret)]);
        self::assertResponseRedirects(self::SETTINGS);
        $this->assertSecurityMail('two-factor sign-in is on');
        $backupCodes = $this->backupCodesOn($browser->followRedirect());
        self::assertCount(10, $backupCodes);
        self::assertSame([], $this->backupCodesOn($browser->request('GET', self::SETTINGS)), 'Shown once');

        // This device is trusted, the next one is not
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();
        $trusted = $this->forgetDevice($browser);

        $browser->request('GET', '/en/puzzle?page=2');
        self::assertResponseRedirects('/two-factor?return=/en/puzzle?page%3D2');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('form.keyboard-keep #two-factor-code'));

        // The phone offers the app's code only in a field like this; a backup code has letters, so a page of its own
        $field = $crawler->filter('#two-factor-code');
        self::assertSame(['one-time-code', 'numeric', null], [$field->attr('autocomplete'), $field->attr('inputmode'), $field->attr('autofocus')]);
        self::assertSame('/two-factor?return=/en/puzzle?page%3D2&backup=1', $crawler->selectLink('Use a backup code')->attr('href'));

        // The code used at the set-up is used up; a backup code works once
        $this->submit($browser, $crawler, 'Continue', ['code' => $this->codeOf($secret)]);
        self::assertResponseStatusCodeSame(422);
        $this->submit($browser, $browser->getCrawler(), 'Continue', ['code' => $backupCodes[0]]);
        self::assertResponseRedirects('/en/puzzle?page=2');
        $browser->followRedirect();
        self::assertResponseIsSuccessful();

        $this->forgetDevice($browser);
        $this->submit($browser, $browser->request('GET', '/two-factor'), 'Continue', ['code' => $backupCodes[0]]);
        self::assertResponseStatusCodeSame(422);
        $this->submit($browser, $browser->getCrawler(), 'Continue', ['code' => $this->codeOf($secret, stepsLater: 1)]);
        self::assertResponseRedirects('/en/my-profile');

        // A changed cookie is no cookie
        $this->forgetDevice($browser);
        $browser->getCookieJar()->set(new BrowserCookie($trusted->getName(), '9' . $trusted->getValue()));
        $browser->request('GET', '/en/puzzle');
        self::assertResponseStatusCodeSame(303);
    }

    public function testWithoutTheCodeNothingShowsOrSavesTheAccount(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        $this->turnOn($browser);
        $this->forgetDevice($browser);

        foreach (['/', self::SETTINGS, '/en/settings/security'] as $url) {
            $browser->request('GET', $url);
            self::assertStringStartsWith('/two-factor', (string) $browser->getResponse()->headers->get('Location'), $url);
        }

        // Help stays open - as a guest
        $crawler = $browser->request('GET', '/en/contact');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $crawler->html());
        self::assertResponseNotHasHeader('X-Debug-Exception');

        // Whoever took the account over may have turned it on: "Put my address back" goes past it
        $browser->request('GET', '/undo-email-change/' . str_repeat('ab', 32));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="undo-email-change-dead"]');

        // A poll has nobody to type a code
        $browser->request('GET', '/en/puzzle', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);

        // A sent form does nothing and leads back to its page
        $browser->request('POST', self::SETTINGS, ['action' => 'off', '_token' => 'csrf-token'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost' . self::SETTINGS,
        ]);
        self::assertResponseRedirects('/two-factor?return=' . self::SETTINGS);
        self::assertSame(1, $this->setUps());

        // A frame leaves for the whole page - only a frame: Turbo loads such a page twice, a wrong code's error would be gone
        $browser->request('GET', '/two-factor', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertSelectorExists('meta[name="turbo-visit-control"][content="reload"]');
        $browser->request('GET', '/two-factor');
        self::assertSelectorNotExists('meta[name="turbo-visit-control"]');
    }

    public function testAPageLeftOpenOverTheEndOfTheThirtyDaysStillSaves(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        [$secret] = $this->turnOn($browser);
        $crawler = $browser->request('GET', self::SETTINGS);

        // Thirty days and an hour since the code
        $trusted = $this->forgetDevice($browser);
        $twoFactorId = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM admin_two_factor');
        self::assertIsString($twoFactorId);
        $ended = TestClock::now()->modify('-1 hour')->getTimestamp();
        $browser->getCookieJar()->set(new BrowserCookie(
            $trusted->getName(),
            $ended . '.' . self::getContainer()->get(TwoFactorCrypto::class)->signDevice($twoFactorId, $ended),
        ));

        $browser->request('GET', '/en/puzzle', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->submit($browser, $crawler, 'Make new backup codes', ['code' => $this->codeOf($secret, stepsLater: 1)]);
        self::assertResponseRedirects(self::SETTINGS);
        $browser->followRedirect();
        self::assertResponseRedirects('/two-factor?return=' . self::SETTINGS);
    }

    public function testTheRememberMeCookieAloneIsAskedToo(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        $this->givePassword($browser);
        $crawler = $browser->request('GET', self::SETTINGS);
        $this->submit($browser, $crawler, 'Turn on', ['current_password' => self::PASSWORD, 'code' => $this->codeOf($this->secretOn($crawler))]);
        $email = $this->emailOf(PlayerFixture::PLAYER_REGULAR);
        $browser->getCookieJar()->clear();

        $browser->submit($browser->request('GET', '/login')->filter('#login-form')->form(['email' => $email, 'password' => self::PASSWORD]), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        $rememberMe = $browser->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($rememberMe);
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($rememberMe);

        $browser->request('GET', '/en/puzzle');
        self::assertResponseRedirects('/two-factor?return=/en/puzzle');
    }

    public function testNewBackupCodesAndTurningItOffNeedACode(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        [$secret, $old] = $this->turnOn($browser);

        $crawler = $browser->request('GET', self::SETTINGS);
        $this->submit($browser, $crawler, 'Turn off', ['code' => '']);
        self::assertResponseStatusCodeSame(422);
        $this->submit($browser, $browser->getCrawler(), 'Turn off', ['code' => 'wrong']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->setUps());

        $this->submit($browser, $browser->getCrawler(), 'Make new backup codes', ['code' => $old[0]]);
        self::assertResponseRedirects(self::SETTINGS);
        $new = $this->backupCodesOn($browser->followRedirect());
        self::assertCount(10, $new);
        self::assertSame([], array_intersect($old, $new));

        $crawler = $browser->request('GET', self::SETTINGS);
        $this->submit($browser, $crawler, 'Turn off', ['code' => $old[1]]);
        self::assertResponseStatusCodeSame(422);
        $this->submit($browser, $browser->getCrawler(), 'Turn off', ['code' => $this->codeOf($secret, stepsLater: 1)]);
        self::assertResponseRedirects('/en/settings/security');
        $this->assertSecurityMail('two-factor sign-in is off');
        self::assertSame(0, $this->setUps());

        $this->forgetDevice($browser);
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();
    }

    public function testAnAdminMustHaveIt(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseRedirects(self::SETTINGS . '?return=/admin/vouchers?page%3D1');
        $crawler = $browser->followRedirect();
        $secret = $this->secretOn($crawler);
        $this->submit($browser, $crawler, 'Turn on', ['code' => $this->codeOf($secret)]);
        $crawler = $browser->followRedirect();
        self::assertSame(self::ADMIN_PAGE, $crawler->selectLink('I saved them, continue')->attr('href'));
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseIsSuccessful();

        // On a new device the pages ask for the code like any other
        $trusted = $this->forgetDevice($browser);
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseRedirects('/two-factor?return=/admin/vouchers?page%3D1');
        $browser->getCookieJar()->set($trusted);

        // Another app, never without one
        $crawler = $browser->request('GET', self::SETTINGS);
        self::assertCount(0, $crawler->selectButton('Turn off'));
        $this->submit($browser, $crawler, 'Set up another authenticator app', ['code' => $this->codeOf($secret, stepsLater: 1)]);
        self::assertResponseRedirects(self::SETTINGS);
        self::assertNotSame($secret, $this->secretOn($browser->followRedirect()));
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertStringStartsWith(self::SETTINGS, (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAnAdminTurnsItOffForAPlayerWithALostPhoneButNotForAnAdmin(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        $this->turnOn($browser);
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->turnOn($browser);
        self::assertSame(2, $this->setUps());

        $crawler = $browser->request('GET', '/admin/two-factor');
        $this->submit($browser, $crawler, 'Turn off two-factor', ['email' => 'nobody@example.com']);
        self::assertResponseStatusCodeSame(422);
        $this->submit($browser, $browser->getCrawler(), 'Turn off two-factor', ['email' => $this->emailOf(PlayerFixture::PLAYER_ADMIN)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', 'admin');

        $this->submit($browser, $browser->getCrawler(), 'Turn off two-factor', ['email' => $this->emailOf(PlayerFixture::PLAYER_REGULAR)]);
        self::assertResponseRedirects('/admin/two-factor');
        $this->assertSecurityMail('two-factor sign-in is off');
        self::assertSame(1, $this->setUps());

        // The console command's message is the way for an admin
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ResetTwoFactor($this->userIdOf(PlayerFixture::PLAYER_ADMIN)));
        self::assertSame(0, $this->setUps());
    }

    public function testTooManyCodesStopEvenTheRightOne(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        [$secret] = $this->turnOn($browser);
        $this->forgetDevice($browser);

        $attempts = self::getContainer()->get('limiter.two_factor')->create($this->userIdOf(PlayerFixture::PLAYER_REGULAR));
        $attempts->reset();
        $attempts->consume(10);

        $this->submit($browser, $browser->request('GET', '/two-factor'), 'Continue', ['code' => $this->codeOf($secret, stepsLater: 1)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#two-factor-code-error', 'Too many tries');
        $attempts->reset();
    }

    public function testNobodyElseIsAsked(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers');
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('GET', '/two-factor');
        self::assertResponseRedirects('/login?return=/two-factor');

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET moderator_since = :now WHERE id = :id',
            ['now' => TestClock::now()->format('c'), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/admin/puzzle-approvals');
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/admin/two-factor');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheStoreReviewersAreNotOfferedIt(): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE user_account SET email = 'play-review@myspeedpuzzling.com' WHERE user_id = :id",
            ['id' => $this->userIdOf(PlayerFixture::PLAYER_REGULAR)],
        );

        self::getContainer()->get('doctrine')->getManager()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $browser->request('GET', '/en/settings/security')->filter('[data-testid="settings-two-factor"]'));
        $browser->request('GET', self::SETTINGS);
        self::assertResponseRedirects('/en/settings/security');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryLanguage(string $locale): void
    {
        $browser = $this->browserOf(PlayerFixture::PLAYER_REGULAR);
        $url = self::getContainer()->get('router')->generate('settings_two_factor', ['_locale' => $locale]);
        $crawler = $browser->request('GET', $url);
        self::assertStringNotContainsString('two_factor.', $crawler->html());

        $form = $crawler->filter('form.keyboard-keep')->form(['code' => $this->codeOf($this->secretOn($crawler))]);
        $browser->submit($form, serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        $this->keepDeviceCookie($browser);
        self::assertStringNotContainsString('two_factor.', $browser->followRedirect()->html());

        $this->forgetDevice($browser);
        $browser->request('GET', '/two-factor?_locale=' . $locale);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('two_factor.', (string) $browser->getResponse()->getContent());
        self::assertSelectorExists('html[lang="' . $locale . '"]');
    }

    /**
     * The admins' gate goes by path: a page for admins only anywhere else would open without the second factor
     */
    public function testEveryAdminOnlyRouteIsUnderAdmin(): void
    {
        self::bootKernel();
        $outside = [];

        foreach (self::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            $class = is_string($controller) ? explode('::', $controller)[0] : '';

            if (str_contains($class, '\\Controller\\Admin\\') && preg_match('#^/admin(/|$)#', $route->getPath()) !== 1) {
                $outside[] = $name;
            }
        }

        self::assertSame([], $outside);
    }

    private function browserOf(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @return array{string, list<string>} the secret and the backup codes
     */
    private function turnOn(KernelBrowser $browser): array
    {
        $crawler = $browser->request('GET', self::SETTINGS);
        $secret = $this->secretOn($crawler);
        $this->submit($browser, $crawler, 'Turn on', ['code' => $this->codeOf($secret)]);
        self::assertResponseRedirects(self::SETTINGS);

        return [$secret, $this->backupCodesOn($browser->followRedirect())];
    }

    private function givePassword(KernelBrowser $browser): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET password = :password WHERE user_id = :id',
            ['password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), 'id' => $this->userIdOf(PlayerFixture::PLAYER_REGULAR)],
        );
        self::getContainer()->get('doctrine')->getManager()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
    }

    private function userIdOf(string $playerId): string
    {
        $userId = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($userId);

        return $userId;
    }

    private function emailOf(string $playerId): string
    {
        $email = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT email FROM user_account WHERE user_id = :id', ['id' => $this->userIdOf($playerId)]);
        self::assertIsString($email);

        return $email;
    }

    private function assertSecurityMail(string $subject): void
    {
        $messages = self::getMailerMessages();
        $mail = end($messages);
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsStringIgnoringCase($subject, (string) $mail->getSubject());
        self::assertStringContainsString($this->emailOf(PlayerFixture::PLAYER_REGULAR), $mail->toString());
    }

    private function setUps(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM admin_two_factor');
        self::assertIsInt($count);

        return $count;
    }

    private function forgetDevice(KernelBrowser $browser): BrowserCookie
    {
        $forgotten = null;

        foreach ($browser->getCookieJar()->all() as $cookie) {
            if (str_starts_with($cookie->getName(), 'msp_2fa_')) {
                $forgotten = $cookie;
                $browser->getCookieJar()->expire($cookie->getName());
            }
        }

        // Nothing to forget after it was turned off = the cookie is still there, only worth nothing
        self::assertNotNull($forgotten);

        return $forgotten;
    }

    private function secretOn(Crawler $crawler): string
    {
        return str_replace(' ', '', $crawler->filter('.font-monospace')->text());
    }

    /**
     * @return list<string>
     */
    private function backupCodesOn(Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="backup-codes"] li')->each(static fn (Crawler $code): string => $code->text());
    }

    private function codeOf(string $secret, int $stepsLater = 0): string
    {
        return Totp::code($secret, Totp::stepAt(TestClock::now()->getTimestamp()) + $stepsLater);
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(KernelBrowser $browser, Crawler $crawler, string $button, array $values): void
    {
        $browser->submit($crawler->selectButton($button)->form(), $values, ['HTTP_ORIGIN' => 'http://localhost']);
        $this->keepDeviceCookie($browser);
    }

    private function keepDeviceCookie(KernelBrowser $browser): void
    {
        // The frozen clock is months behind the real one BrowserKit goes by: it drops the cookie as expired
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'msp_2fa_')) {
                self::assertTrue($cookie->isHttpOnly());
                $browser->getCookieJar()->set(new BrowserCookie($cookie->getName(), $cookie->getValue()));
            }
        }
    }
}
