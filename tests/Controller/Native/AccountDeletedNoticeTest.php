<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AccountDeletionRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\AccountDeletionRequestRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\AccountDeletedNoticeCookie;
use SpeedPuzzling\Web\Value\AccountDeletionToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Deleting the account an app is signed in to signs the app out, and the Android shell lands at Home within 2 s
 * (`TabStartOver.plan`, `landAtHome`) - the goodbye page is hardly seen. So the guest Home says "Your account has been
 * deleted" once (AccountDeletedNoticeCookie, docs/features/account-deletion.md "In the apps"). Server side only: the
 * builds already out get it, old shells (`bridge-components: []`) as well as current ones.
 */
final class AccountDeletedNoticeTest extends WebTestCase
{
    private const string ANDROID_CURRENT = 'MySpeedPuzzling Android/1.0.0; build/1240; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar nav-badges overlay share haptic system-browser]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';

    /**
     * @return iterable<string, array{string}>
     */
    public static function apps(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            yield $platform . ' (old shell)' => [$userAgent];
        }

        yield 'Android (current shell)' => [self::ANDROID_CURRENT];
    }

    #[DataProvider('apps')]
    public function testDeletingTheAppsOwnAccountSaysItOnceAtHome(string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving, $player] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        $browser->loginUser($leaving, 'main');

        $this->confirm($browser, $path);

        self::assertResponseRedirects('/account-deleted');
        $marker = $this->markerSetBy($browser);
        self::assertNotNull($marker, 'The deletion\'s redirect leaves the marker');

        // A flag only: nothing about the account, short-lived, for the apps' own pages, out of reach of page scripts
        self::assertSame(AccountDeletedNoticeCookie::VALUE, $marker->getValue());
        self::assertStringNotContainsString($leaving->email, (string) $marker);
        self::assertStringNotContainsString($leaving->userId, (string) $marker);
        self::assertStringNotContainsString($leaving->id->toString(), (string) $marker);
        self::assertStringNotContainsString($player->code, (string) $marker);
        self::assertStringNotContainsString($player->id->toString(), (string) $marker);
        self::assertSame('/native/', $marker->getPath());
        self::assertTrue($marker->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $marker->getSameSite());
        self::assertLessThanOrEqual(AccountDeletedNoticeCookie::LIFETIME_SECONDS, $marker->getMaxAge());
        self::assertGreaterThan(0, $marker->getMaxAge());

        // The goodbye page as before
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Your account has been deleted', $crawler->filter('main')->text());

        // The sign-out lands at Home: the tab's start URL, then the guest Home - saying it
        $browser->request('GET', '/native/tab/home');
        self::assertResponseRedirects('/native/en/welcome');
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        $notice = $crawler->filter('[data-testid="native-welcome-account-deleted"]');
        self::assertCount(1, $notice);
        self::assertSame('status', $notice->attr('role'));
        self::assertStringContainsString('Your account has been deleted', $notice->text());
        self::assertStringContainsString('all your data are gone for good', $notice->text());
        self::assertStringNotContainsString($leaving->email, $crawler->filter('main')->text());
        self::assertStringNotContainsString('Leaving Soon', $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('[data-testid="native-welcome-sign-in"]'), 'The rest of the guest Home as always');

        // Cleared by that page, never kept as a page copy, never shared
        self::assertTrue($this->markerClearedBy($browser));
        self::assertNull($browser->getCookieJar()->get(AccountDeletedNoticeCookie::NAME, '/native/'));
        self::assertSame('no-cache', $crawler->filter('meta[name="turbo-cache-control"]')->attr('content'));
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);

        // Once: the next Home is the plain guest Home
        $crawler = $browser->request('GET', '/native/en/welcome');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="native-welcome-account-deleted"]'));
        self::assertNull($this->markerSetBy($browser), 'Nothing to clear any more');
    }

    /**
     * The link opened in an app signed in to nobody: no sign-out, no landing - and no cookie at all (#164)
     */
    #[DataProvider('apps')]
    public function testDeletingSignedOutLeavesNoMarker(string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);

        $this->confirm($browser, $this->deletionPath($browser, $leaving));

        self::assertResponseRedirects('/account-deleted');
        self::assertSame([], $browser->getResponse()->headers->getCookies());
    }

    /**
     * Signed in to another account than the link's: it stays signed in, its Home is the hub
     */
    #[DataProvider('apps')]
    public function testDeletingAnotherAccountLeavesNoMarker(string $userAgent): void
    {
        $browser = $this->client($userAgent);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $path);
        $browser->submit($crawler->filter('[data-testid="account-deletion-other-account-continue"]')->form());
        $browser->followRedirect();
        $this->confirm($browser, $path);
        self::assertResponseRedirects('/account-deleted');
        self::assertNull($this->markerSetBy($browser));
    }

    public function testTheWebNeverGetsNorReadsTheMarker(): void
    {
        $browser = $this->client(null);
        [$leaving] = $this->seedAccountWithPlayer($browser);
        $path = $this->deletionPath($browser, $leaving);
        $browser->loginUser($leaving, 'main');

        $this->confirm($browser, $path);

        self::assertResponseRedirects('/account-deleted');
        self::assertNull($this->markerSetBy($browser));

        // A browser carrying one anyway: no notice, the cookie neither read nor cleared
        $browser->getCookieJar()->set(new BrowserCookie(AccountDeletedNoticeCookie::NAME, AccountDeletedNoticeCookie::VALUE, path: '/native/'));
        $crawler = $browser->request('GET', '/native/en/welcome');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="native-welcome-account-deleted"]'));
        self::assertNull($this->markerSetBy($browser));
        self::assertFalse($this->markerClearedBy($browser));
    }

    /**
     * Signed in again before Home was opened: the hub, and the marker goes - a later sign-out landing on the guest Home
     * must not claim a deletion
     */
    public function testSignedInAgainTheMarkerIsDropped(): void
    {
        $browser = $this->client(self::ANDROID_CURRENT);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->getCookieJar()->set(new BrowserCookie(AccountDeletedNoticeCookie::NAME, AccountDeletedNoticeCookie::VALUE, path: '/native/'));

        $browser->request('GET', '/native/en/welcome');

        self::assertResponseRedirects();
        self::assertStringNotContainsString('/native/', (string) $browser->getResponse()->headers->get('Location'));
        self::assertTrue($this->markerClearedBy($browser));
    }

    private function markerClearedBy(KernelBrowser $browser): bool
    {
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === AccountDeletedNoticeCookie::NAME && $cookie->getPath() === AccountDeletedNoticeCookie::PATH) {
                return $cookie->isCleared();
            }
        }

        return false;
    }

    private function markerSetBy(KernelBrowser $browser): null|Cookie
    {
        foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === AccountDeletedNoticeCookie::NAME) {
                return $cookie->isCleared() ? null : $cookie;
            }
        }

        return null;
    }

    private function confirm(KernelBrowser $browser, string $path): void
    {
        // The deletion form's own CSRF token is stateless (same-origin), as on the page
        $browser->request('POST', $path, ['_token' => 'csrf-token', 'confirm' => '1'], [], ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function client(null|string $userAgent): KernelBrowser
    {
        return self::createClient(server: ['HTTP_ACCEPT_LANGUAGE' => 'en'] + ($userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]));
    }

    private function deletionPath(KernelBrowser $browser, UserAccount $userAccount): string
    {
        $token = AccountDeletionToken::generate();

        $browser->getContainer()->get(AccountDeletionRequestRepository::class)->save(new AccountDeletionRequest(
            Uuid::uuid7(),
            $userAccount,
            $token->selector,
            $token->hashedVerifier(),
            TestClock::now()->modify('-30 minutes'),
            TestClock::now()->modify('+30 minutes'),
        ));
        $browser->getContainer()->get(EntityManagerInterface::class)->flush();

        return '/delete-account/' . $token->toString();
    }

    /**
     * @return array{UserAccount, Player}
     */
    private function seedAccountWithPlayer(KernelBrowser $browser): array
    {
        $userId = 'msp|' . bin2hex(random_bytes(4));
        $email = sprintf('goodbye.notice+%s@example.com', bin2hex(random_bytes(4)));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->changePassword(password_hash('a-properly-long-passphrase', PASSWORD_ARGON2ID));
        $player = new Player(Uuid::uuid7(), 'GN' . bin2hex(random_bytes(2)), $userId, 'Leaving Soon', TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist($player);
        $entityManager->flush();

        return [$userAccount, $player];
    }
}
