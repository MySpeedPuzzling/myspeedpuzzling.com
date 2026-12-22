<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/referral-program.md "In the apps": the code field, the referral page and its links exist only in an app
 * that sells membership, from the version whose review described them (D7).
 */
final class ReferralProgramInTheAppsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function apps(): iterable
    {
        foreach (['iOS', 'Android'] as $platform) {
            $selling = NativeAppPurchaseCanaryTest::SELLING_APP_USER_AGENTS[$platform];
            $version = static fn (string $userAgent, string $number): string => str_replace("MySpeedPuzzling {$platform};", "MySpeedPuzzling {$platform}/{$number};", $userAgent);

            yield "{$platform}, reviewed with it" => [$version($selling, PlatformDetector::REFERRAL_PROGRAM_APP_VERSION), true];
            yield "{$platform}, the version before" => [$version($selling, '1.3.0'), false];
            yield "{$platform}, no version" => [$selling, false];
            yield "{$platform}, new but selling nothing" => [$version(str_replace('store-subscription', 'share', $selling), PlatformDetector::REFERRAL_PROGRAM_APP_VERSION), false];
        }
    }

    #[DataProvider('apps')]
    public function testOnlyAReviewedAppShowsIt(string $userAgent, bool $shown): void
    {
        $this->overrideFeatureFlagEnv('STORE_BILLING_ENABLED_IOS', true);
        $this->overrideFeatureFlagEnv('STORE_BILLING_ENABLED_ANDROID', true);
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET referral_program_joined_at = ' . TestClock::SQL_NOW . ', referral_program_suspended = false WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/_components/ReferralCodeInput');
        self::assertSame($shown, $browser->getResponse()->getStatusCode() !== 404, 'the code field answers');

        $membership = $browser->request('GET', '/en/membership');
        self::assertResponseIsSuccessful();
        self::assertCount($shown ? 1 : 0, $membership->filter('[data-testid="store-paywall-referral"] input'));

        $you = $browser->request('GET', '/native/en/you');
        self::assertResponseIsSuccessful();
        self::assertCount($shown ? 1 : 0, $you->filter('[data-testid="native-you-account"] a[href="/en/referral-program"]'));

        $browser->request('GET', '/en/referral-program');
        self::assertResponseStatusCodeSame($shown ? 200 : 404);

        if ($shown) {
            $this->assertNothingToBuyOnTheWeb($browser);
            self::assertSelectorExists('[data-controller="share-link"]');
            self::assertSelectorNotExists('[data-action*="clipboard#copyToClipboard"]');
        }
    }

    private function assertNothingToBuyOnTheWeb(KernelBrowser $browser): void
    {
        $html = (string) $browser->getResponse()->getContent();

        foreach (['stripe.com', '/en/buy-membership', '6.00', 'start-free-trial'] as $marker) {
            self::assertStringNotContainsString($marker, $html);
        }
    }
}
