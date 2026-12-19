<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GetAppControllerTest extends WebTestCase
{
    private const string IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
    private const string ANDROID_PHONE = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
    private const string COMPUTER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const string APP = 'MySpeedPuzzling Android/1.0; Hotwire Native Android; ' . self::ANDROID_PHONE;

    public function testBeforeTheLaunchEverybodyGetsThePageAndNothingIsCounted(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/get-app?from=qr', server: ['HTTP_USER_AGENT' => self::IPHONE]);

        self::assertStringEndsWith('/puzzle-tracker-app', self::location($browser));
        self::assertSame([], self::clicks($browser));

        // Nothing links to it yet either
        $browser->request('GET', '/en/puzzle-tracker-app');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href^="/get-app"]');
    }

    public function testEachDeviceGetsItsStoreAndTheClickIsCounted(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::launch($browser);

        $browser->request('GET', '/get-app?from=newsletter', server: ['HTTP_USER_AGENT' => self::IPHONE]);
        self::assertStringStartsWith('https://apps.apple.com/app/id6700000001?', self::location($browser));
        self::assertStringContainsString('ct=newsletter', self::location($browser));

        $browser->request('GET', '/get-app?from=newsletter', server: ['HTTP_USER_AGENT' => self::ANDROID_PHONE]);
        self::assertStringStartsWith('https://play.google.com/store/apps/details?id=com.myspeedpuzzling.app', self::location($browser));

        // Somebody else's text never becomes a campaign or a row
        $browser->request('GET', '/get-app?from=buy-my-pills', server: ['HTTP_USER_AGENT' => self::ANDROID_PHONE]);
        self::assertStringNotContainsString('pills', self::location($browser));

        // A computer has no store of its own - unless the link names one
        $browser->request('GET', '/get-app?from=footer', server: ['HTTP_USER_AGENT' => self::COMPUTER]);
        self::assertStringEndsWith('/puzzle-tracker-app', self::location($browser));
        $browser->request('GET', '/get-app?from=app_page&store=ios', server: ['HTTP_USER_AGENT' => self::COMPUTER]);
        self::assertStringStartsWith('https://apps.apple.com/', self::location($browser));

        // Not clicks: a robot, a prefetch, the app itself
        $browser->request('GET', '/get-app?from=qr', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
        $browser->request('GET', '/get-app?from=qr', server: ['HTTP_USER_AGENT' => self::IPHONE, 'HTTP_SEC_PURPOSE' => 'prefetch']);
        $browser->request('GET', '/get-app?from=qr', server: ['HTTP_USER_AGENT' => self::APP]);
        self::assertStringEndsWith('/puzzle-tracker-app', self::location($browser));

        self::assertSame([
            'app_page web_computer' => 1,
            'footer web_computer' => 1,
            'newsletter web_android' => 1,
            'newsletter web_ios' => 1,
            'other web_android' => 1,
        ], self::clicks($browser));
    }

    public function testOnceTheAppsArePublicTheWebsiteLinksToThemButTheAppsDoNot(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::launch($browser);

        $browser->request('GET', '/en/puzzle-tracker-app', server: ['HTTP_USER_AGENT' => self::COMPUTER]);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'a[href="/get-app?from=footer"]');
        self::assertSelectorCount(2, 'a[href^="/get-app?from=app_page"]');

        $browser->request('GET', '/en/puzzle-tracker-app', server: ['HTTP_USER_AGENT' => self::APP]);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href^="/get-app"]');
    }

    public function testOnlyTheIphoneAppIsOut(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::launch($browser, android: '');

        $browser->request('GET', '/get-app?from=newsletter', server: ['HTTP_USER_AGENT' => self::IPHONE]);
        self::assertStringStartsWith('https://apps.apple.com/app/id6700000001?', self::location($browser));

        // Google Play has no page of the app yet: our own page, also for a link that names the store
        $browser->request('GET', '/get-app?from=newsletter', server: ['HTTP_USER_AGENT' => self::ANDROID_PHONE]);
        self::assertStringEndsWith('/puzzle-tracker-app', self::location($browser));
        $browser->request('GET', '/get-app?from=newsletter&store=android', server: ['HTTP_USER_AGENT' => self::COMPUTER]);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (a new response: PHPStan keeps the previous request's narrowing)
        self::assertStringEndsWith('/puzzle-tracker-app', self::location($browser));

        $browser->request('GET', '/en/puzzle-tracker-app', server: ['HTTP_USER_AGENT' => self::ANDROID_PHONE]);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'a[href="/get-app?from=footer"]');
        self::assertSelectorCount(1, 'a[href^="/get-app?from=app_page"]');
        self::assertSelectorExists('a[href="/get-app?from=app_page&store=ios"]');
        // The official badge of the public app only; the footer's links the store page itself, without a campaign
        self::assertSelectorExists('main a[href="/get-app?from=app_page&store=ios"] img[src*="/img/store-badges/app-store-en"]');
        self::assertSelectorNotExists('img[src*="/img/store-badges/google-play-"]');
        self::assertSelectorExists('.footer-store-badges a[href="https://apps.apple.com/app/id6700000001"]');
    }

    public function testThePageShowsTheAppInItsOwnLanguage(): void
    {
        $browser = self::createClient();

        foreach (['en' => '/en/puzzle-tracker-app', 'cs' => '/sledovani-puzzli-aplikace', 'de' => '/de/puzzle-tracker-app', 'es' => '/es/aplicacion-seguimiento-puzzles', 'fr' => '/fr/application-suivi-puzzles', 'ja' => '/ja/パズルトラッカーアプリ'] as $locale => $path) {
            $crawler = $browser->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertStringContainsString(sprintf('img/app/year-%s.', $locale), (string) $crawler->filter('.app-page-hero-phone')->attr('src'));
            self::assertFileExists(sprintf(__DIR__ . '/../../public/img/app/year-%s.webp', $locale));
        }

        // An iPhone's screen has no place inside the Android app
        $browser->request('GET', '/en/puzzle-tracker-app', server: ['HTTP_USER_AGENT' => self::APP]);
        self::assertSelectorNotExists('.app-page-hero-phone');
        self::assertSelectorExists('.app-page-mascot');
    }

    private static function launch(KernelBrowser $browser, string $android = '2020-01-01'): void
    {
        $container = $browser->getContainer();
        $container->set(AppLaunch::class, new AppLaunch($container->get(ClockInterface::class), '2020-01-01', $android));
    }

    private static function location(KernelBrowser $browser): string
    {
        self::assertResponseStatusCodeSame(302);

        return (string) $browser->getResponse()->headers->get('Location');
    }

    /**
     * @return array<string, int>
     */
    private static function clicks(KernelBrowser $browser): array
    {
        /** @var array<string, int|string> $rows */
        $rows = $browser->getContainer()->get(Connection::class)->fetchAllKeyValue(
            "SELECT segment || ' ' || device, value FROM app_metric_day WHERE metric = 'get_app_click' ORDER BY 1",
        );

        return array_map(intval(...), $rows);
    }
}
