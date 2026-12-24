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
 * "Merry Christmas, puzzlers!" (docs/features/announcement-modals.md): every signed-in player registered at least 3 days
 * ago, 24-26 December 2026, on the web and in the apps, once - also right after another announcement modal.
 */
final class Christmas2026AnnouncementTest extends WebTestCase
{
    use OpensAnnouncementModal;

    private const string MODAL = '#announcement-modal[data-autoshow-modal-name-value="christmas_2026"]';
    private const string CHRISTMAS = '2026-12-24 08:00:00';
    private const string LONG_AGO = '2026-10-01 12:00:00';

    /**
     * @return iterable<string, array{string, string, string|null, bool}>
     */
    public static function cases(): iterable
    {
        yield 'a member on Christmas Eve' => [self::CHRISTMAS, self::LONG_AGO, null, true];
        yield 'still 26 December in Hawaii' => ['2026-12-27 09:59:00', self::LONG_AGO, null, true];
        yield 'not before Christmas Eve' => ['2026-12-23 23:59:59', self::LONG_AGO, null, false];
        yield 'not after Christmas' => ['2026-12-27 12:00:00', self::LONG_AGO, null, false];
        yield 'not next Christmas: the text is about this December' => ['2027-12-24 12:00:00', self::LONG_AGO, null, false];
        yield 'not a newcomer' => [self::CHRISTMAS, '2026-12-21 08:00:01', null, false];
        yield 'in the iOS app' => [self::CHRISTMAS, self::LONG_AGO, NativeChromeTest::ios('button', 'auth-state', 'top-bar'), true];
        yield 'in the Android app' => [self::CHRISTMAS, self::LONG_AGO, 'MySpeedPuzzling Android/1.3.0; build/1700; Hotwire Native Android; Turbo Native Android;', true];
        yield 'not on a page the Android app fetches beside its web view' => [self::CHRISTMAS, self::LONG_AGO, 'okhttp/5.3.2', false];
    }

    #[DataProvider('cases')]
    public function testWhoGetsIt(string $now, string $registeredAt, null|string $userAgent, bool $expected): void
    {
        $browser = $this->signedIn($now, $registeredAt);

        $crawler = $this->announcementOn($browser, '/en/faq', $userAgent !== null ? ['HTTP_USER_AGENT' => $userAgent] : []);

        self::assertCount($expected ? 1 : 0, $crawler->filter(self::MODAL));
        self::assertSame($expected ? 1 : 0, $this->impressions($browser));
    }

    public function testItComesRightAfterTheVoucherModalAndOnlyOnce(): void
    {
        $browser = $this->signedIn(self::CHRISTMAS, self::LONG_AGO);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player_modal_impression (id, player_id, modal, displayed_at) VALUES (gen_uuid_v7(), :player, 'gift_voucher', '2026-12-20 20:00:00')",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        self::assertCount(1, $this->announcementOn($browser, '/en/faq')->filter(self::MODAL));
        self::assertCount(0, $this->announcementOn($browser, '/en/hub')->filter('#announcement-modal'));
        self::assertSame(1, $this->impressions($browser));
    }

    public function testInTheAppsItWaitsWhileASheetIsOpen(): void
    {
        $browser = $this->signedIn(self::CHRISTMAS, self::LONG_AGO);
        $app = ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')];

        self::assertCount(0, $this->announcementOn($browser, $browser->getContainer()->get('router')->generate('native_menu', ['_locale' => 'en']), server: $app)->filter('#announcement-modal'));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->impressions($browser));

        self::assertCount(1, $this->announcementOn($browser, '/en/faq', server: $app)->filter(self::MODAL));
    }

    public function testEveryLanguageHasItsOwnTexts(): void
    {
        $browser = $this->signedIn(self::CHRISTMAS, self::LONG_AGO);
        $seen = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $browser->getContainer()->get(Connection::class)->executeStatement("DELETE FROM player_modal_impression WHERE modal = 'christmas_2026'");
            $modal = $this->announcementOn($browser, $browser->getContainer()->get('router')->generate('faq', ['_locale' => $locale]))->filter(self::MODAL);
            self::assertCount(1, $modal, $locale);

            foreach ($modal->filter('.modal-body > *')->each(static fn ($element): string => $element->text()) as $text) {
                self::assertStringNotContainsString('christmas_2026', $text);
                self::assertNotContains($text, $seen, "{$locale}: falls back to another language");
                $seen[] = $text;
            }
        }

        self::assertCount(30, $seen);
    }

    private function signedIn(string $now, string $registeredAt): KernelBrowser
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the clock set below
        $browser->disableReboot();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($now)));
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET registered_at = :registeredAt WHERE id = :id',
            ['registeredAt' => $registeredAt, 'id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        return $browser;
    }

    private function impressions(KernelBrowser $browser): int
    {
        $count = $browser->getContainer()->get(Connection::class)
            ->executeQuery("SELECT COUNT(*) FROM player_modal_impression WHERE player_id = :id AND modal = 'christmas_2026'", ['id' => PlayerFixture::PLAYER_WITH_STRIPE])
            ->fetchOne();

        return is_numeric($count) ? (int) $count : -1;
    }
}
