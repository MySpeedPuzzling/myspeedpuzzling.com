<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\EventSubscriber\NativeAppMinimumVersionSubscriber;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' native chrome on the server side (docs/features/mobile-apps/native-chrome.md): what a shell advertising a
 * component gets, what an older shell (TestFlight 1.0.0: `social-sign-in` only) keeps, and the web unchanged.
 */
final class NativeChromeTest extends WebTestCase
{
    public const string WEB = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    /** The first TestFlight build */
    public const string IOS_1_0_0 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';

    public static function ios(string ...$components): string
    {
        return 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [' . implode(' ', $components) . ']';
    }

    public static function android(string ...$components): string
    {
        return 'MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [' . implode(' ', $components) . ']; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';
    }

    public function testTheAuthStateIsReportedOnlyToAShellThatListens(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertSelectorNotExists('[data-controller="native-auth-state"]');

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
        self::assertSelectorNotExists('[data-controller="native-auth-state"]');

        foreach ([self::ios('social-sign-in', 'auth-state'), self::android('auth-state')] as $userAgent) {
            $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertSame('false', $crawler->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-signed-in-value'));
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::ios('auth-state')]);
        self::assertSame('true', $crawler->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-signed-in-value'));
    }

    public function testTheUpdatePageIsOffByDefault(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="native-update-required"]');
    }

    public function testVersionComparison(): void
    {
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld('1.0.0', '1.1.0'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld('1.9', '1.10'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld(null, '1.0.0'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isTooOld('1.1.0', '1.1.0'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isTooOld('2.0.0', '1.1.0'));
    }

    public function testAnOldAppGetsTheUpdatePageAndKeepsTheLegalPages(): void
    {
        $previous = $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] ?? null;
        $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] = '1.1.0';

        try {
            $browser = self::createClient();

            $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-testid="native-update-required"]');
            self::assertSelectorExists('a[href="https://apps.apple.com/app/id6841723655"]');

            $browser->request('GET', '/en/privacy-policy', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
            self::assertSelectorNotExists('[data-testid="native-update-required"]');

            // A current version, Android (no minimum set) and the web are untouched
            foreach ([self::ios('auth-state'), self::android(), self::WEB] as $userAgent) {
                $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertSelectorNotExists('[data-testid="native-update-required"]');
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['NATIVE_APP_MIN_VERSION_IOS']);
            } else {
                $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] = $previous;
            }
        }
    }
}
