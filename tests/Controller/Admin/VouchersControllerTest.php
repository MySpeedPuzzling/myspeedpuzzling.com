<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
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
        self::assertSame('Available 1', $crawler->filter('[data-testid="voucher-states"] [aria-current]')->text());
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

    public function testAnAdminCreatesVouchersAndSeesTheCodesOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/vouchers/new');
        self::assertResponseIsSuccessful();
        $browser->submitForm('Create vouchers', [
            'create_vouchers_form[type]' => 'percentage_discount',
            'create_vouchers_form[percentage]' => '15',
            'create_vouchers_form[count]' => '2',
            'create_vouchers_form[validUntil]' => '2099-12-31',
            'create_vouchers_form[note]' => 'Admin page test',
        ]);
        self::assertResponseRedirects('/admin/vouchers');

        $codes = explode("\n", trim($browser->followRedirect()->filter('[data-testid="created-voucher-codes"] textarea')->text(normalizeWhitespace: false)));
        self::assertCount(2, $codes);
        $stored = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT code, percentage_discount, max_uses, valid_until FROM voucher WHERE internal_note = :note', ['note' => 'Admin page test']);
        self::assertEqualsCanonicalizing($codes, array_column($stored, 'code'));
        self::assertSame([15, 1, '2099-12-31 23:59:59'], [$stored[0]['percentage_discount'], $stored[0]['max_uses'], $stored[0]['valid_until']]);

        $browser->request('GET', '/admin/vouchers');
        self::assertStringNotContainsString($codes[0], (string) $browser->getResponse()->getContent());
    }

    public function testVouchersThatMakeNoSenseAreRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (
            [
            'A discount needs its percentage' => ['type' => 'percentage_discount', 'validUntil' => '2099-12-31'],
            'This day is already over' => ['type' => 'percentage_discount', 'percentage' => '10', 'validUntil' => '2020-01-01'],
            'A free months code works once' => ['type' => 'free_months', 'months' => '3', 'maxUses' => '5', 'validUntil' => '2099-12-31'],
            ] as $error => $fields
        ) {
            $browser->request('GET', '/admin/vouchers/new');
            $values = [];

            foreach ($fields as $name => $value) {
                $values['create_vouchers_form[' . $name . ']'] = $value;
            }

            $browser->submitForm('Create vouchers', $values);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('form[name="create_vouchers_form"]', $error);
        }
    }

    public function testOnlyAdminsCreateVouchers(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/admin/vouchers/new');

        self::assertResponseStatusCodeSame(403);
    }
}
