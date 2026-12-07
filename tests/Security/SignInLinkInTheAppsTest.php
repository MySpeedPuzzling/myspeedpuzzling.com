<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The e-mailed sign-in link in the apps (docs/features/mobile-apps/links-and-quick-actions.md, "The e-mailed sign-in
 * link in the app"): asked for in the sign-in sheet, it books `/native/after-sign-in` - the path that closes the sheet.
 * The link itself never runs in the sheet (it opens as a page of its own), so it lands on the profile; the 6-digit code
 * typed into the sheet keeps the path. RC walk 2026-12-03: Android looped on the refresh, iOS ended on "No connection".
 * Android lands at the Me tab's root (`/native/signed-in`, `replace_root` in its path configuration - Known issue #8:
 * the profile was pushed over the link's page and the guest gate, two Backs); iOS keeps the profile.
 */
final class SignInLinkInTheAppsTest extends WebTestCase
{
    private const string WEB_SELF_SUBMIT = "getElementById('sign-in-link-check-form').submit()";

    private const string APP_SELF_SUBMIT = "document.addEventListener('turbo:load'";

    private const string ANDROID_WITH_TOP_BAR = 'Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';

    public function testTheLinkInTheAppsLandsOnTheProfileWithAndWithoutAPassword(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            foreach (['with password' => true, 'without password' => false] as $case => $withPassword) {
                self::ensureKernelShutdown();
                $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
                $email = $this->seedAccount($browser, $withPassword);
                $url = $this->linkFor($browser, $email, NativeHistoricalLocationController::AFTER_SIGN_IN);

                $crawler = $browser->request('GET', $url);
                $message = $platform . ', ' . $case;

                // Asked for in this WebView: sent at once - on iOS through Turbo once the page has settled (a WebView
                // navigation cut into the visit that brought the page: "No connection"), on Android as a plain POST
                // (Hotwire Android routes the redirect as a visit by itself)
                $content = (string) $browser->getResponse()->getContent();
                $form = $crawler->filter('#sign-in-link-check-form');

                if ($platform === 'iOS') {
                    self::assertStringContainsString(self::APP_SELF_SUBMIT, $content, $message);
                    self::assertStringNotContainsString(self::WEB_SELF_SUBMIT, $content, $message);
                    self::assertSame('true', $form->attr('data-turbo'), $message);
                    self::assertSame('replace', $form->attr('data-turbo-action'), $message);
                } else {
                    self::assertStringContainsString(self::WEB_SELF_SUBMIT, $content, $message);
                    self::assertStringNotContainsString(self::APP_SELF_SUBMIT, $content, $message);
                    self::assertSame('false', $form->attr('data-turbo'), $message);
                }

                $browser->submit($form->form());

                self::assertResponseRedirects($platform === 'Android' ? NativeTabController::SIGNED_IN : '/en/my-profile', 302, $message);
                $token = $browser->getContainer()->get(TokenStorageInterface::class)->getToken();
                self::assertNotNull($token, $message);
                $this->assertChainEndsOnAPage($browser, $message);
            }
        }
    }

    public function testALinkFromOutsideTheAppLandsOnTheProfileToo(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);
        $url = $this->linkFor($browser, $this->seedAccount($browser, true), NativeHistoricalLocationController::AFTER_SIGN_IN);

        // Another WebView: "Sign in to the app?" first - its button sends the same (on iOS Turbo) form
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-app-confirm"]'));
        self::assertStringNotContainsString(self::APP_SELF_SUBMIT, (string) $browser->getResponse()->getContent());
        self::assertSame('true', $crawler->filter('#sign-in-link-check-form')->attr('data-turbo'));

        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
        self::assertResponseRedirects('/en/my-profile');
    }

    public function testALinkFromOutsideTheAndroidAppLandsAtTheMeTabsRoot(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);
        $url = $this->linkFor($browser, $this->seedAccount($browser, true), NativeHistoricalLocationController::AFTER_SIGN_IN);

        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', $url);
        self::assertCount(1, $crawler->filter('[data-testid="sign-in-link-app-confirm"]'));

        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
        self::assertResponseRedirects(NativeTabController::SIGNED_IN);

        // The Me tab's first screen in one more redirect (the own profile for this shell without the native top bar)
        $browser->followRedirect();
        self::assertResponseRedirects();
        self::assertStringStartsWith('/en/player-profile/', (string) $browser->getResponse()->headers->get('Location'));
        $this->assertChainEndsOnAPage($browser, 'from outside');

        // A shell with the top bar starts the Me tab on the "You" page
        $browser->request('GET', NativeTabController::SIGNED_IN, server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_TOP_BAR]);
        self::assertResponseRedirects('/native/en/you');
    }

    public function testInTheAppsANormalBookedPageStaysTheLinksTarget(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);
        $url = $this->linkFor($browser, $this->seedAccount($browser, true), '/en/puzzle');

        $crawler = $browser->request('GET', $url);
        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

        self::assertResponseRedirects('/en/puzzle');
    }

    public function testNoSheetOnlyPathIsALinksLandingWhateverWasBooked(): void
    {
        foreach (['/native/after-sign-in', '/native/after-sign-in/', '/%6Eative/after-sign-in', '/refresh_historical_location', '/resume_historical_location', '/recede_historical_location'] as $booked) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);
            $url = $this->linkFor($browser, $this->seedAccount($browser, true), $booked);

            $crawler = $browser->request('GET', $url);
            $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

            self::assertResponseRedirects(NativeTabController::SIGNED_IN, message: $booked);
        }
    }

    public function testALegacyAccountStillGetsTheFreshPasswordPrompt(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $email = $this->seedAccount($browser, false, legacy: true);
            $url = $this->linkFor($browser, $email, NativeHistoricalLocationController::AFTER_SIGN_IN);

            $crawler = $browser->request('GET', $url);

            // The plain POST on both platforms: a Turbo submit lost the prompt sheet on iOS
            self::assertSame('false', $crawler->filter('#sign-in-link-check-form')->attr('data-turbo'), $platform);
            self::assertStringContainsString(self::WEB_SELF_SUBMIT, (string) $browser->getResponse()->getContent(), $platform);

            $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

            self::assertResponseRedirects('/set-password', message: $platform);
        }
    }

    public function testTheCodeInTheSheetKeepsTheSheetsClosingPath(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $platform => $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $email = $this->seedAccount($browser, true);
            $this->linkFor($browser, $email, NativeHistoricalLocationController::AFTER_SIGN_IN);

            $browser->request('POST', '/verify-code', [
                'code' => $this->codeFromLastMail(),
                '_token' => 'csrf-token',
                'return' => NativeHistoricalLocationController::AFTER_SIGN_IN,
            ], [], ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseRedirects(NativeHistoricalLocationController::AFTER_SIGN_IN, 303, $platform);

            // Turbo follows the redirect inside the form submission: the sheet closes, the tab under it reloads
            $browser->request('GET', NativeHistoricalLocationController::AFTER_SIGN_IN, server: [
                'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
            ]);
            self::assertResponseRedirects(NativeHistoricalLocationController::REFRESH, 302, $platform);
        }
    }

    public function testTheWebLinkLandsWhereItAlwaysDid(): void
    {
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser, true), '/en/puzzle');

        $crawler = $browser->request('GET', $url);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::WEB_SELF_SUBMIT, $content);
        self::assertStringNotContainsString(self::APP_SELF_SUBMIT, $content);
        self::assertSame('false', $crawler->filter('#sign-in-link-check-form')->attr('data-turbo'));

        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());
        self::assertResponseRedirects('/en/puzzle');
    }

    public function testInABrowserALinkAskedForInTheAppLandsOnTheProfile(): void
    {
        // Asked for in the app's sheet, opened in the phone's browser: the sheet's path means nothing there - it went
        // to the home page through two redirects, now to the profile like any link without a booked page
        $browser = self::createClient();
        $url = $this->linkFor($browser, $this->seedAccount($browser, true), NativeHistoricalLocationController::AFTER_SIGN_IN);

        $crawler = $browser->request('GET', $url);
        $browser->submit($crawler->filter('#sign-in-link-check-form')->form());

        self::assertResponseRedirects('/en/my-profile');
    }

    /**
     * Follows the redirects to the page the app shows: never a historical location, never /native/after-sign-in.
     */
    private function assertChainEndsOnAPage(KernelBrowser $browser, string $message): void
    {
        for ($hop = 0; $hop < 5 && $browser->getResponse()->isRedirect(); $hop++) {
            $location = (string) $browser->getResponse()->headers->get('Location');
            self::assertStringNotContainsString('historical_location', $location, $message);
            self::assertStringNotContainsString(NativeHistoricalLocationController::AFTER_SIGN_IN, $location, $message);
            $browser->followRedirect();
        }

        self::assertResponseIsSuccessful($message);
    }

    private function seedAccount(KernelBrowser $browser, bool $withPassword, bool $legacy = false): string
    {
        $email = sprintf('applink+%s@example.com', bin2hex(random_bytes(4)));
        $account = new UserAccount(Uuid::uuid7(), 'msp|applink' . bin2hex(random_bytes(4)), $email, TestClock::now());

        if ($legacy) {
            $account->applyAuth0Import($email, null, true, TestClock::now());
        } elseif ($withPassword) {
            $account->changePassword(password_hash('app-link-test', PASSWORD_BCRYPT, ['cost' => 4]));
        }

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($account);
        $entityManager->flush();

        return $email;
    }

    /**
     * Asks for a link through the real form (in this browser / WebView) and returns the URL from the e-mail.
     */
    private function linkFor(KernelBrowser $browser, string $email, string $return): string
    {
        // Fresh client IP per request: the per-IP limiter's cache outlives the test
        $browser->setServerParameter('REMOTE_ADDR', sprintf('198.51.100.%d', random_int(1, 254)));
        $browser->request('POST', '/login-link', ['email' => $email, '_token' => 'csrf-token', 'return' => $return], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(303);

        $message = self::getMailerMessages()[0] ?? null;
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#(https?://[^"\s]*/login-link/check\?[^"\s]+)#', (string) $message->getHtmlBody(), $matches));

        return html_entity_decode($matches[1]);
    }

    private function codeFromLastMail(): string
    {
        $message = self::getMailerMessages()[0] ?? null;
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('/^(\d{6}) /', (string) $message->getSubject(), $matches));

        return $matches[1];
    }
}
