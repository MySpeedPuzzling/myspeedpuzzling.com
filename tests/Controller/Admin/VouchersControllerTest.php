<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class VouchersControllerTest extends WebTestCase
{
    public function testVouchersListIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers');

        $this->assertResponseRedirects('/login?return=/admin/vouchers');
    }

    public function testVouchersAvailableTabNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers?tab=available');

        $this->assertResponseRedirects('/login?return=/admin/vouchers?tab%3Davailable');
    }

    public function testVouchersUsedTabNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers?tab=used');

        $this->assertResponseRedirects('/login?return=/admin/vouchers?tab%3Dused');
    }

    public function testVouchersExpiredTabNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/vouchers?tab=expired');

        $this->assertResponseRedirects('/login?return=/admin/vouchers?tab%3Dexpired');
    }

    public function testTheAdminSeesBoughtVouchersApartFromIssuedOnes(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: 'cs_test_admin_page',
            paymentIntentId: 'pi_test_admin_page',
            playerId: PlayerFixture::PLAYER_REGULAR,
            months: 3,
            quantity: 1,
            amountTotal: 45000,
            currency: 'czk',
            locale: 'cs',
            paidAt: new DateTimeImmutable('2026-12-01 10:00:00'),
        ));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/vouchers?origin=bought');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr');
        self::assertCount(1, $rows);
        self::assertStringContainsString('Bought', $rows->text());
        self::assertStringContainsString('450 CZK', $rows->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $rows->text());
        self::assertStringNotContainsString(substr(VoucherFixture::VOUCHER_AVAILABLE_CODE, 0, 4), $rows->text());

        $crawler = $browser->request('GET', '/admin/vouchers?origin=issued');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('450 CZK', $crawler->filter('tbody')->text());
        self::assertStringContainsString('Issued', $crawler->filter('tbody')->text());
    }
}
