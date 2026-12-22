<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\TwoFactor;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Tests\ConfiguresSocialLoginProviders;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\SocialLoginHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;

/**
 * Two-factor and "Sign in with Google": the provider has a second factor of its own, so players are not asked for ours -
 * admins are
 */
final class SocialSignInTest extends WebTestCase
{
    use ConfiguresSocialLoginProviders;

    private const string PASSWORD = 'two-factor-test-password';

    protected function setUp(): void
    {
        $_SERVER['TWO_FACTOR_ENABLED'] = $_ENV['TWO_FACTOR_ENABLED'] = '1';
        SocialLoginHttpMock::reset();
        $this->enableSocialLoginProvider(OauthProvider::Google);
    }

    protected function tearDown(): void
    {
        $_SERVER['TWO_FACTOR_ENABLED'] = $_ENV['TWO_FACTOR_ENABLED'] = '0';
        $this->restoreSocialLoginEnv();

        parent::tearDown();
    }

    public function testAPlayerIsAskedAfterAPasswordOnly(): void
    {
        $browser = $this->withTwoFactor(PlayerFixture::PLAYER_REGULAR);
        $this->connectGoogle(PlayerFixture::PLAYER_REGULAR);

        $this->signInWithGoogle($browser);
        self::assertStringNotContainsString('login', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();

        // The session ends, the remember-me cookie goes on: still signed in through Google
        $browser->getCookieJar()->expire('MOCKSESSID');
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        $social = $this->socialCookie($browser);
        self::assertNotNull($social);

        // The same browser, now with the password
        $this->signInWithPassword($browser);
        self::assertNull($this->socialCookie($browser));
        $browser->request('GET', '/en/puzzle');
        self::assertResponseRedirects('/two-factor?return=/en/puzzle');

        // A copy of the cookie is worth nothing after a sign-out
        $browser->request('GET', '/logout');
        $browser->getCookieJar()->clear();
        $browser->getCookieJar()->set($social);
        $browser->request('GET', '/login');
        $this->connection()->executeStatement('UPDATE user_account SET remember_me_generation = remember_me_generation + 1 WHERE user_id = :id', ['id' => $this->account(PlayerFixture::PLAYER_REGULAR)['user_id']]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/puzzle');
        self::assertResponseRedirects('/two-factor?return=/en/puzzle');
    }

    public function testTurnedOnWhileSignedInThroughGoogleItIsNotAskedForLater(): void
    {
        $browser = self::createClient();
        $this->connectGoogle(PlayerFixture::PLAYER_REGULAR);
        $this->signInWithGoogle($browser);
        self::assertNull($this->socialCookie($browser), 'Nobody without two-factor needs the cookie');

        $this->turnOn($browser);
        self::assertNotNull($this->socialCookie($browser));
        // Without the 30 days the turning on gave this device
        foreach ($browser->getCookieJar()->all() as $cookie) {
            if (preg_match('/^msp_2fa_[0-9a-f]{32}$/', $cookie->getName()) === 1) {
                $browser->getCookieJar()->expire($cookie->getName());
            }
        }
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();
    }

    public function testAnAdminIsAskedAfterGoogleToo(): void
    {
        $browser = $this->withTwoFactor(PlayerFixture::PLAYER_ADMIN);
        $this->connectGoogle(PlayerFixture::PLAYER_ADMIN);
        $this->signInWithGoogle($browser);
        self::assertNotNull($this->socialCookie($browser));

        foreach (['/en/puzzle', '/admin/vouchers'] as $page) {
            $browser->request('GET', $page);
            self::assertResponseRedirects('/two-factor?return=' . $page);
        }
    }

    public function testAMailboxAloneConnectsNoNewGoogleAccount(): void
    {
        $browser = $this->withTwoFactor(PlayerFixture::PLAYER_REGULAR);
        $this->signInWithGoogle($browser, $this->account(PlayerFixture::PLAYER_REGULAR)['email']);

        self::assertResponseRedirects('/login');
        self::assertSame(0, $this->connection()->fetchOne("SELECT COUNT(*) FROM oauth_identity WHERE provider_user_id = 'g-two-factor'"));
    }

    /**
     * Set up on another device: this browser starts with nothing
     */
    private function withTwoFactor(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);
        $this->turnOn($browser);
        $browser->getCookieJar()->clear();

        return $browser;
    }

    private function turnOn(KernelBrowser $browser): void
    {
        $crawler = $browser->request('GET', '/en/settings/security/two-factor');
        $secret = str_replace(' ', '', $crawler->filter('.font-monospace')->text());
        $browser->submit(
            $crawler->selectButton('Turn on')->form(),
            ['code' => Totp::code($secret, Totp::stepAt(TestClock::now()->getTimestamp()))],
            ['HTTP_ORIGIN' => 'http://localhost'],
        );
        self::assertResponseRedirects('/en/settings/security/two-factor');
        $this->keepCookies($browser);
    }

    private function connectGoogle(string $playerId): void
    {
        $account = $this->account($playerId);
        $this->connection()->insert('oauth_identity', [
            'id' => Uuid::uuid7()->toString(),
            'user_account_id' => $account['id'],
            'provider' => 'google',
            'provider_user_id' => 'g-two-factor',
            'email_at_link' => $account['email'],
            'linked_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function signInWithGoogle(KernelBrowser $browser, string $email = 'somebody@gmail.com'): void
    {
        $browser->request('GET', '/login/social/google');
        parse_str((string) parse_url((string) $browser->getResponse()->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);

        SocialLoginHttpMock::queue(
            self::json(['access_token' => 'google-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::json(['sub' => 'g-two-factor', 'email' => $email, 'email_verified' => true, 'name' => 'Google User']),
        );
        $browser->request('GET', '/login/social/google/callback?code=fake-code&state=' . $query['state']);
        self::assertResponseRedirects();
        $this->keepCookies($browser);
    }

    private function signInWithPassword(KernelBrowser $browser): void
    {
        $account = $this->account(PlayerFixture::PLAYER_REGULAR);
        $this->connection()->executeStatement(
            'UPDATE user_account SET password = :password WHERE id = :id',
            ['password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), 'id' => $account['id']],
        );
        // Signed out by hand: only the cookie of the Google sign-in is left
        $browser->getCookieJar()->expire('MOCKSESSID');
        $browser->getCookieJar()->expire('REMEMBERME');
        $browser->submit(
            $browser->request('GET', '/login')->filter('#login-form')->form(['email' => $account['email'], 'password' => self::PASSWORD]),
            serverParameters: ['HTTP_ORIGIN' => 'http://localhost'],
        );
        self::assertResponseRedirects();
    }

    private function socialCookie(KernelBrowser $browser): null|BrowserCookie
    {
        foreach ($browser->getCookieJar()->all() as $cookie) {
            if (str_starts_with($cookie->getName(), 'msp_2fa_social_')) {
                return $cookie;
            }
        }

        return null;
    }

    private function keepCookies(KernelBrowser $browser): void
    {
        // The frozen clock is behind the real one BrowserKit goes by: it can drop a cookie as expired
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'msp_2fa_')) {
                self::assertTrue($cookie->isHttpOnly());
                $browser->getCookieJar()->set(new BrowserCookie($cookie->getName(), $cookie->getValue(), path: '/', domain: 'localhost'));
            }
        }
    }

    /**
     * @return array{id: string, user_id: string, email: string}
     */
    private function account(string $playerId): array
    {
        /** @var array{id: string, user_id: string, email: string} $account */
        $account = $this->connection()->fetchAssociative(
            'SELECT user_account.id, user_account.user_id, user_account.email FROM user_account JOIN player ON player.user_id = user_account.user_id WHERE player.id = :id',
            ['id' => $playerId],
        );

        return $account;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
