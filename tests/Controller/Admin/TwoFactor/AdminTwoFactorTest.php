<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin\TwoFactor;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ResetAdminTwoFactor;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCookie;
use SpeedPuzzling\Web\Services\AdminTwoFactor\Totp;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

final class AdminTwoFactorTest extends WebTestCase
{
    private const string ADMIN_PAGE = '/admin/vouchers?page=1';

    protected function setUp(): void
    {
        $_SERVER['ADMIN_TWO_FACTOR_ENABLED'] = $_ENV['ADMIN_TWO_FACTOR_ENABLED'] = '1';
    }

    protected function tearDown(): void
    {
        $_SERVER['ADMIN_TWO_FACTOR_ENABLED'] = $_ENV['ADMIN_TWO_FACTOR_ENABLED'] = '0';

        parent::tearDown();
    }

    public function testAnAdminSetsItUpAndThenGivesACodeOnEveryNewDevice(): void
    {
        $browser = $this->adminBrowser();

        // First visit: nothing opens before it is set up
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseRedirects('/admin/two-factor/setup?return=/admin/vouchers?page%3D1');
        $crawler = $browser->followRedirect();
        $secret = $this->secretOn($crawler);
        self::assertSame($secret, $crawler->filter('[data-controller="copy-link"]')->attr('data-copy-link-url-value'));
        self::assertCount(1, $crawler->filter('form.keyboard-keep #two-factor-code'), 'The iOS app keeps it above the keyboard');

        $this->submitCode($browser, $crawler, 'Turn on', '000000');
        self::assertResponseStatusCodeSame(422);
        self::assertSame($secret, $this->secretOn($browser->getCrawler()), 'A wrong code must not change the QR code already scanned');

        $this->submitCode($browser, $browser->getCrawler(), 'Turn on', $this->codeOf($secret));
        self::assertResponseStatusCodeSame(303);
        $crawler = $browser->followRedirect();
        $backupCodes = $crawler->filter('.alert-warning li')->each(static fn (Crawler $code): string => $code->text());
        self::assertCount(10, $backupCodes);
        self::assertSame(self::ADMIN_PAGE, $crawler->selectLink('I saved them, continue')->attr('href'));

        // Shown once
        self::assertCount(0, $browser->request('GET', '/admin/two-factor')->filter('.alert-warning li'));

        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseIsSuccessful();

        // Another device: the code that was used is refused, a backup code works - once
        $this->forgetDevice($browser);
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseRedirects('/admin/two-factor/code?return=/admin/vouchers?page%3D1');
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('form.keyboard-keep #two-factor-code'));
        $this->submitCode($browser, $crawler, 'Continue', $this->codeOf($secret));
        self::assertResponseStatusCodeSame(422);

        $this->submitCode($browser, $browser->getCrawler(), 'Continue', $backupCodes[0]);
        self::assertResponseRedirects(self::ADMIN_PAGE);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();

        $this->forgetDevice($browser);
        $crawler = $browser->request('GET', '/admin/two-factor/code');
        $this->submitCode($browser, $crawler, 'Continue', $backupCodes[0]);
        self::assertResponseStatusCodeSame(422);

        // The next code of the app
        $this->submitCode($browser, $browser->getCrawler(), 'Continue', $this->codeOf($secret, stepsLater: 1));
        self::assertResponseRedirects('/admin/moderation');

        // A form sent from a device not trusted (any more) does nothing and leads back to its page
        $trusted = $browser->getCookieJar()->get(AdminTwoFactorCookie::NAME, '/admin');
        self::assertNotNull($trusted);
        $this->forgetDevice($browser);
        $browser->request('POST', '/admin/two-factor', ['action' => 'reset', '_token' => 'csrf-token'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/admin/two-factor',
        ]);
        self::assertResponseRedirects('/admin/two-factor/code?return=/admin/two-factor');

        // A changed cookie is no cookie
        $browser->getCookieJar()->set(new BrowserCookie(AdminTwoFactorCookie::NAME, '9' . $trusted->getValue(), path: '/admin'));
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseStatusCodeSame(303);

        // The reset (the console command's message) forgets the trusted devices with the app
        $browser->getCookieJar()->set($trusted);
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertResponseIsSuccessful();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ResetAdminTwoFactor($this->adminUserId()));
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertStringStartsWith('/admin/two-factor/setup', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testNewBackupCodesReplaceTheOldOnesAndAnotherAppStartsOver(): void
    {
        $browser = $this->adminBrowser();
        $crawler = $browser->request('GET', '/admin/two-factor/setup');
        $this->submitCode($browser, $crawler, 'Turn on', $this->codeOf($this->secretOn($crawler)));
        $old = $browser->followRedirect()->filter('.alert-warning li')->first()->text();

        $browser->submit($browser->getCrawler()->selectButton('Make new backup codes')->form(), [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/admin/two-factor');
        $codes = $browser->followRedirect()->filter('.alert-warning li');
        self::assertCount(10, $codes);
        $new = $codes->first()->text();

        $this->forgetDevice($browser);
        $this->submitCode($browser, $browser->request('GET', '/admin/two-factor/code'), 'Continue', $old);
        self::assertResponseStatusCodeSame(422);
        $this->submitCode($browser, $browser->getCrawler(), 'Continue', $new);
        self::assertResponseStatusCodeSame(303);

        $crawler = $browser->request('GET', '/admin/two-factor');
        $browser->submit($crawler->selectButton('Set up another authenticator app')->form(), [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/admin/two-factor/setup');
        $browser->request('GET', self::ADMIN_PAGE);
        self::assertStringStartsWith('/admin/two-factor/setup', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testTooManyCodesStopEvenTheRightOne(): void
    {
        $browser = $this->adminBrowser();
        $crawler = $browser->request('GET', '/admin/two-factor/setup');
        $secret = $this->secretOn($crawler);
        $this->submitCode($browser, $crawler, 'Turn on', $this->codeOf($secret));
        $this->forgetDevice($browser);

        $attempts = self::getContainer()->get('limiter.admin_two_factor')->create($this->adminUserId());
        $attempts->reset();
        $attempts->consume(10);

        $crawler = $browser->request('GET', '/admin/two-factor/code');
        $this->submitCode($browser, $crawler, 'Continue', $this->codeOf($secret, stepsLater: 1));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Too many tries');
        $attempts->reset();
    }

    public function testOnlyAFrameRequestLoadsTheWholePageAgain(): void
    {
        $browser = $this->adminBrowser();

        // Turbo fetches a page with this tag twice: the error of a wrong code would be gone
        $browser->request('GET', '/admin/two-factor/setup');
        self::assertSelectorNotExists('meta[name="turbo-visit-control"]');

        $browser->request('GET', '/admin/two-factor/setup', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertSelectorExists('meta[name="turbo-visit-control"][content="reload"]');
    }

    public function testNobodyElseIsAsked(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers');
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/admin/vouchers');
        self::assertResponseStatusCodeSame(403);
        $browser->request('GET', '/admin/two-factor/setup');
        self::assertResponseStatusCodeSame(403);

        // Outside /admin an admin is not asked either
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();
    }

    public function testACommunityModeratorIsNotAsked(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET moderator_since = :now WHERE id = :id',
            ['now' => TestClock::now()->format('c'), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/puzzle-approvals');

        self::assertResponseIsSuccessful();
    }

    /**
     * The gate goes by path: a page for admins only anywhere else would open without the second factor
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

    private function adminBrowser(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function adminUserId(): string
    {
        $userId = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertIsString($userId);

        return $userId;
    }

    private function forgetDevice(KernelBrowser $browser): void
    {
        $browser->getCookieJar()->expire(AdminTwoFactorCookie::NAME, '/admin');
    }

    private function secretOn(Crawler $crawler): string
    {
        return str_replace(' ', '', $crawler->filter('.font-monospace')->text());
    }

    private function codeOf(string $secret, int $stepsLater = 0): string
    {
        return Totp::code($secret, Totp::stepAt(TestClock::now()->getTimestamp()) + $stepsLater);
    }

    private function submitCode(KernelBrowser $browser, Crawler $crawler, string $button, string $code): void
    {
        $browser->submit($crawler->selectButton($button)->form(), ['code' => $code], ['HTTP_ORIGIN' => 'http://localhost']);

        // The frozen clock is months behind the real one BrowserKit goes by: it drops the cookie as expired
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === AdminTwoFactorCookie::NAME) {
                self::assertTrue($cookie->isHttpOnly());
                self::assertSame(TestClock::now()->modify('+30 days')->getTimestamp(), $cookie->getExpiresTime());
                $browser->getCookieJar()->set(new BrowserCookie($cookie->getName(), $cookie->getValue(), path: '/admin'));
            }
        }
    }
}
