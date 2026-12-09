<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The web's You page - the phone tab bar's Me (phase 1b, YouController): the apps' You page template, four visible
 * groups, the web-only items (Referral Program) and Membership with its trial badge, Log out last; not for search
 * engines; a guest signs in first and comes back.
 */
final class YouPageTest extends WebTestCase
{
    public function testASignedInPlayerSeesTheirFourGroups(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/me');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame(['Your puzzling', 'Your puzzles', 'Your data', 'Account'], $crawler->filter('.you-group > h2')->each(static fn (Crawler $h): string => trim($h->text())));

        $account = $crawler->filter('[data-testid="native-you-account"]');
        self::assertCount(1, $account->filter('[data-testid="menu-membership"]'), 'the web: Membership under Account');
        self::assertCount(1, $account->filter('[data-testid="menu-referral"]'), 'web-only: the Referral Program');
        self::assertCount(0, $account->filter('[data-testid="menu-push"]'), 'push notifications exist only in the apps');
        self::assertCount(1, $crawler->filter('[data-testid="native-you-sign-out"]'));
        self::assertCount(0, $crawler->filter('a[data-native-tab-retap]'), 'the re-tap link is the apps\' only');
        // Getting started and How progress works moved to the ☰ Learn chips
        self::assertCount(0, $crawler->filter('[data-testid="native-you"] a[href="/en/getting-started"]'));
    }

    public function testTheAppsYouPageHasPushNotificationsAndNoReferral(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="native-you-account"] [data-testid="menu-push"]'));
        self::assertCount(0, $crawler->filter('[data-testid="menu-referral"]'));
        self::assertCount(0, $crawler->filter('.badge.bg-success'), 'no trial badge in the apps');
    }

    public function testAGuestSignsInFirst(): void
    {
        $browser = self::createClient();
        $router = self::getContainer()->get(RouterInterface::class);

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $path = $router->generate('you', ['_locale' => $locale]);
            $browser->request('GET', $path);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'), $locale);
        }

        self::assertSame('/muj-prehled', $router->generate('you', ['_locale' => 'cs']), 'cs has no prefix and "já" would be /ja');
    }
}
