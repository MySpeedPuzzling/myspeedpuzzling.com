<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OpensAnnouncementModal;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The one-time gift voucher announcement modal (docs/features/gift-vouchers.md "Announcement modal"): every signed-in
 * player registered at least 3 days ago, only until 20 December, web only, once per player ever.
 */
final class GiftVoucherAnnouncementTest extends WebTestCase
{
    use OpensAnnouncementModal;

    private const string ORDINARY_PAGE = '/en/faq';
    private const string MODAL = '#announcement-modal[data-autoshow-modal-name-value="gift_voucher"]';
    private const string BEFORE_CHRISTMAS = '2026-12-15 12:00:00';

    /**
     * Members get it too - they buy gifts as well (and no free trial offer stands in the way).
     *
     * @return iterable<string, array{string, string, string|null, bool}>
     */
    public static function cases(): iterable
    {
        yield 'a player who is not a member' => [PlayerFixture::PLAYER_REGULAR, self::BEFORE_CHRISTMAS, null, true];
        yield 'a member' => [PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, null, true];
        yield 'not after 20 December' => [PlayerFixture::PLAYER_WITH_STRIPE, '2026-12-21 12:00:00', null, false];
        yield 'not before 15 November' => [PlayerFixture::PLAYER_WITH_STRIPE, '2026-11-10 12:00:00', null, false];
        yield 'never in the iOS app' => [PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, NativeChromeTest::ios('button', 'auth-state', 'top-bar'), false];
        yield 'never in the Android app' => [PlayerFixture::PLAYER_WITH_STRIPE, self::BEFORE_CHRISTMAS, NativeChromeTest::android('button', 'auth-state', 'top-bar'), false];
    }

    #[DataProvider('cases')]
    public function testTheModal(string $player, string $now, null|string $userAgent, bool $expected): void
    {
        $browser = $this->signedIn($player, $now);
        $server = $userAgent !== null ? ['HTTP_USER_AGENT' => $userAgent] : [];

        $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE, server: $server);
        self::assertResponseIsSuccessful();
        $modal = $crawler->filter(self::MODAL);

        if ($expected === false) {
            self::assertCount(0, $modal);
            // Not shown = nothing used up: outside the season the modal waits for next year
            self::assertSame(0, $this->impressions($browser, $player));

            return;
        }

        self::assertCount(1, $modal);
        self::assertSame('/en/gift-membership', $modal->filter('a[data-testid="gift-announcement-buy"]')->attr('href'));
        self::assertStringContainsString('The perfect gift for a puzzler', $modal->filter('#announcement-modal-title')->text());

        // Once per player, ever
        foreach ([self::ORDINARY_PAGE, '/en/hub'] as $laterPage) {
            $crawler = $this->announcementOn($browser, $laterPage);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::MODAL), "Never again, not even on {$laterPage}");
        }

        self::assertSame(1, $this->impressions($browser, $player));
    }

    public function testANewcomerSeesItOnlyAfterThreeDays(): void
    {
        $player = PlayerFixture::PLAYER_WITH_STRIPE;

        foreach (['2026-12-12 12:00:01' => 0, '2026-12-12 12:00:00' => 1] as $registeredAt => $expected) {
            $browser = $this->signedIn($player, self::BEFORE_CHRISTMAS);
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE player SET registered_at = :registeredAt WHERE id = :id',
                ['registeredAt' => $registeredAt, 'id' => $player],
            );

            $crawler = $this->announcementOn($browser, self::ORDINARY_PAGE);
            self::assertResponseIsSuccessful();
            self::assertCount($expected, $crawler->filter(self::MODAL), "Registered {$registeredAt}");
            // A newcomer's one impression is kept for later
            self::assertSame($expected, $this->impressions($browser, $player));

            self::ensureKernelShutdown();
        }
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
