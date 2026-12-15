<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /internal-api/vouchers (docs/features/internal-api.md "Vouchers")
 */
final class VouchersInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    public function testItCreatesDiscountVouchersAndAnswersTheCodes(): void
    {
        $browser = self::createClient();
        $answer = self::callInternalApi($browser, 'POST', '/internal-api/vouchers', [
            'type' => 'percentage_discount', 'percentage' => 20, 'count' => 2, 'validUntil' => '2099-12-31', 'note' => 'API test',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertIsArray($answer['vouchers']);
        $codes = array_column($answer['vouchers'], 'code');
        self::assertCount(2, $codes);
        self::assertSame([20, 20], array_column($answer['vouchers'], 'percentage'));
        self::assertSame([1, 1], array_column($answer['vouchers'], 'maxUses'), 'one player per code unless asked otherwise');
        self::assertSame(['ios' => false, 'android' => false], $answer['usableInApps'], 'no store sells discounts by default');
        self::assertEqualsCanonicalizing(
            $codes,
            self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT code FROM voucher WHERE internal_note = 'API test'"),
        );
    }

    public function testItRefusesWhatTheAdminPageRefuses(): void
    {
        $browser = self::createClient();
        $before = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM voucher');

        foreach (
            [
            'type' => ['type' => 'lifetime', 'validUntil' => '2099-12-31'],
            'percentage' => ['type' => 'percentage_discount', 'percentage' => 101, 'validUntil' => '2099-12-31'],
            'months' => ['type' => 'free_months', 'validUntil' => '2099-12-31'],
            'maxUses' => ['type' => 'free_months', 'months' => 1, 'maxUses' => 2, 'validUntil' => '2099-12-31'],
            'validUntil' => ['type' => 'percentage_discount', 'percentage' => 10, 'validUntil' => '2020-01-01'],
            'percent' => ['type' => 'percentage_discount', 'percentage' => 10, 'percent' => 10, 'validUntil' => '2099-12-31'],
            ] as $field => $body
        ) {
            self::callInternalApi($browser, 'POST', '/internal-api/vouchers', $body);
            self::assertResponseStatusCodeSame(400, $field);
            self::assertStringContainsString('"' . $field . '"', (string) $browser->getResponse()->getContent());
        }

        self::callInternalApi($browser, 'POST', '/internal-api/vouchers', ['type' => 'percentage_discount', 'percentage' => 10, 'validUntil' => '2099-12-31'], token: 'wrong');
        self::assertResponseStatusCodeSame(401);

        self::assertSame($before, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM voucher'));
    }
}
