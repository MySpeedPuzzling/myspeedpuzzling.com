<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The e-mailed sign-in link never swaps a session or signs an app in on its own (docs/features/mobile-apps/
 * links-and-quick-actions.md, "The e-mailed sign-in link"): signed in to another account → "You're signed in as X";
 * in the apps, a link this WebView did not ask for → "Sign in to the app?". Both with a button, no self-submit.
 */
final class SignInLinkGuardTest extends WebTestCase
{
    private const string SELF_SUBMIT = "getElementById('sign-in-link-check-form').submit()";

    /** The iOS app sends the link through Turbo once the page has settled (SignInLinkInTheAppsTest) */
    private const string APP_SELF_SUBMIT = "document.addEventListener('turbo:load'";

    public function testAGuestBrowserStillSignsInAtOnce(): void
    {
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser, 'guard1'));

        $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::SELF_SUBMIT, (string) $browser->getResponse()->getContent());
    }

    public function testSignedInToAnotherAccountTheLinkAsksFirst(): void
    {
        $browser = self::createClient();
        $email = $this->seedAccount($browser, 'guard2');
        $url = $this->linkFor($browser, $email);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::SELF_SUBMIT, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-switch"]'));
        self::assertStringContainsString('gu•••@example.com', $crawler->filter('[data-testid="sign-in-link-submit"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-stay"]'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // Only the player's own click switches
        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
        self::assertResponseRedirects('/en/my-profile');
        $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
        self::assertNotNull($token);
        self::assertSame('msp|guard2', $token->getUserIdentifier());
    }

    public function testSignedInToTheLinksOwnAccountTheLinkSignsInNoSecondTime(): void
    {
        foreach (['web' => null, ...NativeAppPurchaseCanaryTest::APP_USER_AGENTS] as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
            $url = $this->linkFor($browser, $this->seedAccount($browser, 'guard5' . strtolower($platform)));

            $crawler = $browser->request('GET', $url);
            $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
            // The Android app lands at the Me tab's root (LoginLinkSuccessHandler, Known issue #8)
            self::assertResponseRedirects($platform === 'Android' ? NativeTabController::SIGNED_IN : '/en/my-profile', message: $platform);

            // The page under the apps' "Set a fresh password?" sheet reloads when the sheet closes: no second sign-in
            // (within the reuse grace window it put the sheet up again - a loop)
            $browser->request('GET', $url);
            self::assertResponseRedirects('/en/my-profile', message: $platform);
        }
    }

    public function testSignedInToTheLinksOwnAccountTheBookedPageIsWhereItLeads(): void
    {
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser, 'guard6'), '/en/puzzle');

        $crawler = $browser->request('GET', $url);
        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
        self::assertResponseRedirects('/en/puzzle');

        $browser->request('GET', $url);
        self::assertResponseRedirects('/en/puzzle', message: 'the page booked with the link, not the profile');
    }

    public function testInTheAppsTheOwnerOpeningTheLinkAgainLandsOnTheProfileNotTheBookedPage(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $url = $this->linkFor($browser, $this->seedAccount($browser, 'guard7' . strtolower($platform)), '/en/puzzle');

            $crawler = $browser->request('GET', $url);
            $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

            // The apps book /native/after-sign-in, whose refresh_historical_location made Hotwire iOS visit the link page
            // again - redirecting there once more looped. Whatever was booked, the apps land on the profile
            $browser->request('GET', $url);
            self::assertResponseRedirects('/en/my-profile', message: $platform);
        }
    }

    public function testInTheAppsALinkThisWebViewDidNotAskForAsksFirst(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $email = $this->seedAccount($browser, 'guard3' . strtolower($platform));
            $url = $this->linkFor($browser, $email);

            // A fresh WebView (another session): the link came from outside
            $browser->getCookieJar()->clear();
            $crawler = $browser->request('GET', $url);

            self::assertResponseIsSuccessful($platform);
            self::assertStringNotContainsString(self::SELF_SUBMIT, (string) $browser->getResponse()->getContent(), $platform);
            self::assertStringNotContainsString(self::APP_SELF_SUBMIT, (string) $browser->getResponse()->getContent(), $platform);
            self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-app-confirm"]'), $platform);
            self::assertNull($browser->getContainer()->get(TokenStorageInterface::class)->getToken());
        }
    }

    public function testInTheAppsALinkThisWebViewAskedForSignsInAtOnce(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);
        $email = $this->seedAccount($browser, 'guard4');
        // Asked for in this WebView: its session keeps the request's pending code
        $url = $this->linkFor($browser, $email);

        $crawler = $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::SELF_SUBMIT, (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="sign-in-link-app-confirm"]'));
    }

    private function seedAccount(KernelBrowser $browser, string $userId): string
    {
        $email = sprintf('guard+%s@example.com', bin2hex(random_bytes(4)));
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserAccount(Uuid::uuid7(), 'msp|' . $userId, $email, TestClock::now()));
        $entityManager->flush();

        return $email;
    }

    /**
     * Asks for a link through the real form (in this browser / WebView) and returns the URL from the e-mail.
     */
    private function linkFor(KernelBrowser $browser, string $email, null|string $return = null): string
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));
        $browser->request('POST', '/login-link', ['email' => $email, '_token' => 'csrf-token', ...($return !== null ? ['return' => $return] : [])], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($return === null ? '/login-link/sent' : '/login-link/sent?return=' . $return, 303);

        $message = self::getMailerMessages()[0] ?? null;
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#(https?://[^"\s]*/login-link/check\?[^"\s]+)#', (string) $message->getHtmlBody(), $matches));

        return html_entity_decode($matches[1]);
    }
}
