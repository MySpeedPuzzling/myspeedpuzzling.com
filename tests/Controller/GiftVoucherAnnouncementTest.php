<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The one-time gift voucher announcement modal (docs/features/gift-vouchers.md "Announcement modal"): switch
 * GIFT_VOUCHER_ANNOUNCEMENT (off by default | admins | everyone), only before Christmas, web only, once per player ever.
 */
final class GiftVoucherAnnouncementTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string ORDINARY_PAGE = '/en/faq';
    private const string MODAL = '#announcement-modal[data-autoshow-modal-name-value="gift_voucher"]';
    private const string BEFORE_CHRISTMAS = '2026-12-15 12:00:00';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * Members get it too - they buy gifts as well (and no free trial offer stands in the way).
     *
     * @return iterable<string, array{string|null, string, string, string|null, bool}>
     */
    public static function cases(): iterable
    {
        yield 'default (no env): nobody, not even an admin' => [null, PlayerFixture::PLAYER_ADMIN, self::BEFORE_CHRISTMAS, null, false];
        yield 'off: nobody' => ['off', PlayerFixture::PLAYER_ADMIN, self::BEFORE_CHRISTMAS, null, false];
        yield 'admins: an admin' => ['admins', PlayerFixture::PLAYER_ADMIN, self::BEFORE_CHRISTMAS, null, true];
        yield 'admins: not a player' => ['admins', PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, null, false];
        yield 'everyone: a member' => ['everyone', PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, null, true];
        yield 'everyone: not after Christmas Eve' => ['everyone', PlayerFixture::PLAYER_WITH_STRIPE, '2026-12-27 12:00:00', null, false];
        yield 'everyone: not before 15 November' => ['everyone', PlayerFixture::PLAYER_WITH_STRIPE, '2026-11-10 12:00:00', null, false];
        yield 'everyone: never in the iOS app' => ['everyone', PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, NativeChromeTest::ios('button', 'auth-state', 'top-bar'), false];
        yield 'everyone: never in the Android app' => ['everyone', PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, NativeChromeTest::android('button', 'auth-state', 'top-bar'), false];
    }

    #[DataProvider('cases')]
    public function testTheModal(null|string $switch, string $player, string $now, null|string $userAgent, bool $expected): void
    {
        if ($switch !== null) {
            $this->overrideFeatureFlagEnvValue('GIFT_VOUCHER_ANNOUNCEMENT', $switch);
        }

        $browser = $this->signedIn($player, $now);
        $server = $userAgent !== null ? ['HTTP_USER_AGENT' => $userAgent] : [];

        $crawler = $browser->request('GET', self::ORDINARY_PAGE, server: $server);
        self::assertResponseIsSuccessful();
        $modal = $crawler->filter(self::MODAL);

        if ($expected === false) {
            self::assertCount(0, $modal);
            // Nobody let in = nothing used up: the modal waits for the day the switch lets them in
            self::assertSame(0, $this->impressions($browser, $player));

            return;
        }

        self::assertCount(1, $modal);
        self::assertSame('/en/gift-membership', $modal->filter('a[data-testid="gift-announcement-buy"]')->attr('href'));
        self::assertStringContainsString('The perfect gift for a puzzler', $modal->filter('#announcement-modal-title')->text());

        // Once per player, ever
        foreach ([self::ORDINARY_PAGE, '/en/hub'] as $laterPage) {
            $crawler = $browser->request('GET', $laterPage);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::MODAL), "Never again, not even on {$laterPage}");
        }

        self::assertSame(1, $this->impressions($browser, $player));
    }

    private function signedIn(string $playerId, string $now): KernelBrowser
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the clock set below
        $browser->disableReboot();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($now)));
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function impressions(KernelBrowser $browser, string $playerId): int
    {
        $count = $browser->getContainer()->get(Connection::class)
            ->executeQuery(
                "SELECT COUNT(*) FROM player_modal_impression WHERE player_id = :id AND modal = 'gift_voucher'",
                ['id' => $playerId],
            )
            ->fetchOne();

        return is_numeric($count) ? (int) $count : -1;
    }
}
