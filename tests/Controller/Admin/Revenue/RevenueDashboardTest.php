<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin\Revenue;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EstimateStoreShares;
use SpeedPuzzling\Web\Message\RecordExchangeRates;
use SpeedPuzzling\Web\Message\RecordRevenuePayments;
use SpeedPuzzling\Web\Message\RecordStripeSubscriptions;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\CnbHttpMock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStripeRevenueReader;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentKind;
use SpeedPuzzling\Web\Value\Revenue\RevenuePeriod;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;
use SpeedPuzzling\Web\Value\Revenue\StripeSubscriptionFacts;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * docs/features/revenue.md: the sync fills the ledger from Stripe (and survives the Czech National Bank and Stripe being
 * down), re-runs change nothing, and the dashboard shows it - cards per platform, the month's days, the months.
 */
final class RevenueDashboardTest extends WebTestCase
{
    private const string CUSTOMER = 'cus_test_123456789'; // PLAYER_WITH_STRIPE

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        FakeStripeRevenueReader::reset();
        CnbHttpMock::reset();
    }

    protected function tearDown(): void
    {
        FakeStripeRevenueReader::reset();
        CnbHttpMock::reset();
        parent::tearDown();
    }

    public function testTheSyncFillsTheLedgerAndTheDashboardShowsIt(): void
    {
        FakeStripeRevenueReader::$subscriptions = [
            'sub_monthly' => self::subscription('sub_monthly', 'active', 'month', 600, 'EUR', '2026-10-01 09:00'),
            'sub_yearly' => self::subscription('sub_yearly', 'active', 'year', 150000, 'CZK', '2026-10-05 09:00', cancelling: true),
            'sub_trial' => self::subscription('sub_trial', 'trialing', 'month', 600, 'EUR', '2026-10-12 09:00', trialEndsAt: '2026-10-22 09:00'),
            'sub_old' => self::subscription('sub_old', 'canceled', 'month', 600, 'EUR', '2026-08-01 09:00', endedAt: '2026-10-03 09:00'),
        ];
        FakeStripeRevenueReader::$payments = [
            self::payment('txn_1', RevenuePaymentKind::New, '2026-10-01 09:01', 600, 'EUR', 14700, 1400, 'sub_monthly', 'ch_1'),
            self::payment('txn_2', RevenuePaymentKind::New, '2026-10-05 09:01', 150000, 'CZK', 150000, 3500, 'sub_yearly', 'ch_2'),
            self::payment('txn_3', RevenuePaymentKind::Refund, '2026-10-13 10:00', -600, 'EUR', -14700, 0, null, 'ch_1'),
            new RevenuePaymentFacts('txn_4', RevenueSource::Stripe, RevenuePaymentKind::Fee, new DateTimeImmutable('2026-10-02 01:00'), 0, 'CZK', 0, 1000),
        ];
        CnbHttpMock::$down = true;

        $this->sync();

        $database = self::getContainer()->get(Connection::class);
        /** @var list<array{external_id: string, kind: string, subscription_ref: null|string, billing_interval: null|string, player_id: null|string, platform: string}> $rows */
        $rows = $database->fetchAllAssociative('SELECT external_id, kind, subscription_ref, billing_interval, player_id::text AS player_id, platform FROM revenue_payment ORDER BY external_id');
        self::assertSame(['txn_1', 'txn_2', 'txn_3', 'txn_4'], array_column($rows, 'external_id'));
        self::assertSame('refund', $rows[2]['kind']);
        self::assertSame('sub_monthly', $rows[2]['subscription_ref'], 'a refund takes its payment\'s subscription');
        self::assertSame('month', $rows[2]['billing_interval']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $rows[0]['player_id'], 'the player is found by the Stripe customer');
        self::assertSame('year', $rows[1]['billing_interval'], 'the plan comes from the subscription record');
        self::assertSame('web', $rows[0]['platform']);
        self::assertSame(4, self::number($database->fetchOne('SELECT COUNT(*) FROM stripe_subscription_record')));
        self::assertSame(0, self::number($database->fetchOne('SELECT COUNT(*) FROM exchange_rate')), 'the bank was down - nothing kept, nothing failed');

        // The bank is back and Stripe is down: rates are kept, the ledger stays as it was, re-runs add nothing
        CnbHttpMock::$down = false;
        FakeStripeRevenueReader::$failing = true;
        $this->sync();
        FakeStripeRevenueReader::$failing = false;
        $this->sync();
        $this->sync();
        self::assertSame(4, self::number($database->fetchOne('SELECT COUNT(*) FROM revenue_payment')), 'idempotent by the external id');
        self::assertSame('25.000000', $database->fetchOne("SELECT czk_per_unit::text FROM exchange_rate WHERE currency = 'EUR'"));

        $database->executeStatement("UPDATE player SET registered_from = 'web_ios', registered_at = '2025-06-20 10:00:00' WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/revenue?period=this_month');
        $this->assertResponseIsSuccessful();

        $period = $crawler->filter('[data-testid="revenue-period-cards"]');
        self::assertSame('3', $period->filter('[data-card="new"] [data-total]')->text(), 'three started in October');
        self::assertSame('3', $period->filter('[data-card="new"] [data-platform="web"]')->text());
        self::assertSame('0', $period->filter('[data-card="new"] [data-platform="ios"]')->text());
        self::assertStringContainsString('2 paid at once, 1 free trial', self::text($period->filter('[data-card="new"]')->text()));
        self::assertSame('1441', $period->filter('[data-card="revenue"] [data-platform="web"]')->text(), 'without CZK: three of them in half a phone\'s width');
        self::assertSame('CZK 1441', self::text($period->filter('[data-card="revenue"] [data-total]')->text()), '133 + 1465 − 147 − 10, every fee taken off');
        self::assertSame(['CZK 1598', '−CZK 147', '−CZK 10'], $period->filter('[data-part="new"] [data-amount], [data-part="back"] [data-amount], [data-part="own"] [data-amount]')->each(static fn (Crawler $amount): string => self::text($amount->text())));
        self::assertCount(0, $period->filter('[data-part="once"]'), 'no line for what there was not');
        self::assertSame('Players paid CZK 1647', self::text($period->filter('[data-players-paid]')->text()), 'the only amount before tax and fees');
        self::assertStringNotContainsString('&amp;nbsp;', $period->html());
        self::assertSame('1', $period->filter('[data-card="ended"] [data-total]')->text());
        self::assertSame('2', $period->filter('[data-card="active"] [data-total]')->text(), 'who won\'t renew pays until it ends');
        self::assertStringContainsString("of it 1 won't renew", $period->filter('[data-card="active"]')->text());
        self::assertSame('1', $period->filter('[data-card="trials"] [data-total]')->text());

        $mrr = $crawler->filter('[data-card="mrr"]');
        self::assertSame('CZK 258', self::text($mrr->filter('[data-total]')->text()), '€6 at the kept rate of 25 and a twelfth of the year, less their fees');
        self::assertSame('+258 this month', self::text($mrr->filter('[data-growth]')->text()));
        self::assertStringContainsString('2 started paying +258', self::text($mrr->filter('[data-growth-parts]')->text()));
        self::assertStringNotContainsString('free months', $mrr->text(), 'the third part only when there is one');
        self::assertSame('Last month by the 14th: +0', self::text($mrr->filter('[data-last-month]')->text()));
        self::assertSame("of it 1 won't renew, CZK 122", self::text($mrr->filter('[data-wont-renew]')->text()));

        $months = $crawler->filter('[data-testid="revenue-by-month"]');
        self::assertCount(24, $months->filter('li[data-month]'));
        self::assertCount(18, $months->filter('details li[data-month]'), 'the older ones are folded away');
        self::assertSame(['CZK 258', 'CZK 1441'], array_map(self::text(...), $months->filter('li')->eq(0)->filter('[data-mrr], [data-revenue]')->each(static fn (Crawler $amount): string => $amount->text())), 'the same numbers as on the cards');
        self::assertSame('ARR CZK 3096', self::text($months->filter('[data-arr]')->text()));

        self::assertSame('October 2026', $crawler->filter('[data-testid="revenue-month"] [data-month]')->text());
        self::assertCount(2, $crawler->filter('[data-testid="revenue-month"] canvas'));
        self::assertCount(4, $crawler->filter('[data-testid="revenue-months"] canvas'), 'one measure per chart');
        self::assertCount(6, $crawler->filter('[data-controller~="plain-number-chart"] canvas'), 'no comma between the thousands');
        self::assertCount(3, $crawler->filter('[data-testid="revenue-payments"] li'), 'Stripe\'s own fee is no payment row');
        self::assertStringContainsString('€6', $crawler->filter('[data-testid="revenue-payments"]')->text(), 'the price in the player\'s own currency');
        self::assertSame(['New subscriptions 3', 'Payments 3'], $crawler->filter('[data-testid="revenue-lists"] [role="tab"]')->each(static fn (Crawler $tab): string => self::text($tab->text())));
        self::assertCount(1, $crawler->filter('[data-testid="revenue-payments"] li[data-payment-kind="refund"]'));
        self::assertCount(3, $crawler->filter('[data-testid="revenue-payments"] [data-registered-from="web_ios"]'), 'where the payer signed up');

        foreach (['revenue-payments', 'revenue-subscriptions'] as $list) {
            self::assertSame(array_fill(0, 3, 'joined June 2025 · web on iPhone'), $crawler->filter("[data-testid=\"{$list}\"] [data-registered]")->each(static fn (Crawler $joined): string => self::text($joined->text())), 'and when');
        }

        self::assertCount(1, $crawler->filter('[data-testid="revenue-nav"] .active'));

        $crawler = $this->browser->request('GET', '/admin/revenue?period=yesterday&month=2026-09');
        $this->assertResponseIsSuccessful();
        self::assertSame('September 2026', $crawler->filter('[data-testid="revenue-month"] [data-month]')->text());
        self::assertSame('−CZK 147', self::text($crawler->filter('[data-card="revenue"] [data-total]')->text()), 'yesterday only the refund');

        $crawler = $this->browser->request('GET', '/admin/revenue?month=2099-01');
        self::assertSame('Today', $crawler->filter('[data-testid="revenue-periods"] [aria-current]')->text(), 'the page opens on today');
        self::assertSame('October 2026', $crawler->filter('[data-testid="revenue-month"] [data-month]')->text(), 'never past this month');

        $crawler = $this->browser->request('GET', '/admin/store-subscriptions');
        self::assertCount(1, $crawler->filter('[data-testid="revenue-nav"]'), 'the store page is a tab of the section');
    }

    public function testTheListOpensOnNewSubscriptionsAppTrialsIncluded(): void
    {
        $today = TestClock::now()->format('Y-m-d');
        FakeStripeRevenueReader::$subscriptions = [
            'sub_today' => self::subscription('sub_today', 'active', 'year', 150000, 'CZK', $today . ' 08:00', cancelling: true),
            'sub_before' => self::subscription('sub_before', 'active', 'month', 600, 'EUR', '2026-10-01 09:00'),
        ];
        FakeStripeRevenueReader::$payments = [
            self::payment('txn_today', RevenuePaymentKind::New, $today . ' 08:01', 150000, 'CZK', 150000, 3500, 'sub_today', 'ch_today'),
        ];
        $this->sync();
        $trialId = '018d0000-0000-0000-0000-0000000fe001';
        self::getContainer()->get(Connection::class)->insert('store_subscription', [
            'id' => $trialId,
            'store' => 'app_store',
            'store_key' => 'revenue-list-trial',
            'environment' => 'production',
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'product_id' => 'puzzlership.monthly',
            'plan' => 'puzzlership_monthly',
            'state' => 'active',
            'auto_renew' => 'true',
            'offer_phase' => 'free_trial',
            'free_trial_started_at' => $today . ' 09:00:00',
            'free_trial_ends_at' => '2026-10-21 09:00:00',
            'created_at' => $today . ' 09:00:00',
            'updated_at' => $today . ' 09:00:00',
            'last_synced_at' => $today . ' 09:00:00',
        ]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/admin/revenue?period=today');
        $this->assertResponseIsSuccessful();

        $list = $crawler->filter('.tab-pane.active');
        self::assertSame('revenue-subscriptions', $list->attr('data-testid'), 'subscriptions first, payments behind the switch');
        self::assertCount(1, $crawler->filter('[data-testid="revenue-payments"]:not(.active)'));
        $rows = $list->filter('li');
        self::assertSame(['ios', 'web'], $rows->extract(['data-subscription-platform']), 'the newest first, only today\'s');
        self::assertSame(['trial', 'paid'], $rows->extract(['data-subscription-status']));
        self::assertStringContainsString('Free trial until 21 Oct', self::text($rows->eq(0)->text()), 'an app trial is there before it pays');
        self::assertCount(1, $rows->eq(0)->filter('a[href$="/admin/store-subscriptions/' . $trialId . '"]'));
        self::assertCount(1, $rows->eq(1)->filter('[data-plan="yearly"]'));
        self::assertStringContainsString("won't renew", $rows->eq(1)->text());
        self::assertStringContainsString('CZK 1465', self::text($rows->eq(1)->text()), 'what the whole year brings, not a month of it');
        self::assertSame((string) $rows->count(), $crawler->filter('[data-card="new"] [data-total]')->text(), 'the card counts the same rows');
    }

    public function testTheMrrCardIsOneAnswerForEveryPeriod(): void
    {
        // Ended last month on this day, five minutes later than now
        FakeStripeRevenueReader::$subscriptions = [
            'sub_gone' => self::subscription('sub_gone', 'canceled', 'month', 20000, 'CZK', '2026-09-10 09:00', endedAt: '2026-09-14 12:05'),
        ];
        FakeStripeRevenueReader::$payments = [self::payment('txn_gone', RevenuePaymentKind::New, '2026-09-10 09:00', 20000, 'CZK', 20000, 0, 'sub_gone', 'ch_gone')];
        $this->sync();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $card = fn (RevenuePeriod $period): string => self::text($this->browser->request('GET', '/admin/revenue?period=' . $period->value)->filter('[data-card="mrr"]')->text());

        $today = $card(RevenuePeriod::Today);
        self::assertStringContainsString('Last month by the 14th: +200', $today, 'still paying at this minute');
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->sleep(600);

        foreach (RevenuePeriod::cases() as $period) {
            self::assertSame($today, $card($period), $period->value);
        }

        $this->sync();
        self::assertStringContainsString('Last month by the 14th: +0', $card(RevenuePeriod::Today), 'the next sync counts it again');
    }

    public function testTwoWritesInOneSecondAreBothShown(): void
    {
        $price = static fn (int $amount): array => ['sub_price' => self::subscription('sub_price', 'active', 'month', $amount, 'CZK', '2026-10-01 09:00')];
        FakeStripeRevenueReader::$subscriptions = $price(20000);
        FakeStripeRevenueReader::$payments = [self::payment('txn_price', RevenuePaymentKind::New, '2026-10-01 09:01', 20000, 'CZK', 20000, 0, 'sub_price', 'ch_price')];
        $this->sync();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $mrr = fn (): string => self::text($this->browser->request('GET', '/admin/revenue')->filter('[data-card="mrr"] [data-total]')->text());
        self::assertSame('CZK 200', $mrr());

        // The clock stands still: the times of the rows say nothing changed
        FakeStripeRevenueReader::$subscriptions = $price(30000);
        $this->sync();
        self::assertSame('CZK 300', $mrr());
    }

    public function testAPaymentOutsideTheDailyFixingTakesTheMonthlyList(): void
    {
        $paidAt = TestClock::now();
        $database = self::getContainer()->get(Connection::class);
        $database->insert('store_subscription', [
            'id' => '018d0000-0000-0000-0000-0000000fe002',
            'store' => 'app_store',
            'store_key' => 'revenue-other-currency',
            'environment' => 'production',
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'product_id' => 'puzzlership.monthly',
            'plan' => 'puzzlership_monthly',
            'state' => 'active',
            'auto_renew' => 'true',
            'last_snapshot' => json_encode(['transaction' => ['transactionId' => 'tx-clp', 'price' => 5_990_000, 'currency' => 'CLP', 'storefront' => 'CHL', 'purchaseDate' => $paidAt->getTimestamp() * 1000]], JSON_THROW_ON_ERROR),
            'created_at' => $paidAt->format('Y-m-d H:i:s'),
            'updated_at' => $paidAt->format('Y-m-d H:i:s'),
            'last_synced_at' => $paidAt->format('Y-m-d H:i:s'),
        ]);
        $amount = static fn (): mixed => $database->fetchOne("SELECT amount_czk FROM revenue_payment WHERE external_id = 'apple:tx-clp'");

        CnbHttpMock::$down = true;
        $this->sync();
        self::assertFalse($amount(), 'no rate at all yet: it waits for the next sync');

        CnbHttpMock::reset();
        CnbHttpMock::$monthNotPublished = true;
        $this->sync();
        self::assertFalse($amount(), 'an empty list is no rate either');

        CnbHttpMock::reset();
        $this->sync();
        self::assertSame(14975, self::number($amount()), '5,990 pesos at CZK 2.5 per 100');
        $estimate = static fn (): mixed => $database->fetchAssociative("SELECT country, tax_czk, fee_czk FROM revenue_payment WHERE external_id = 'apple:tx-clp'");
        self::assertSame(['country' => 'CL', 'tax_czk' => 2391, 'fee_czk' => 1888], $estimate(), 'Chile\'s 19 % are inside, the store takes 15 % of the rest');
        self::assertSame([$paidAt->modify('first day of previous month')->format('Y-n')], CnbHttpMock::$askedMonths, 'the list of the month before is the valid one');

        CnbHttpMock::reset();
        $this->sync();
        self::assertSame([], CnbHttpMock::$askedMonths, 'kept - not asked again by every sync');

        // A row from before the tax had its column, and one no sync sees any more
        $database->executeStatement("UPDATE revenue_payment SET tax_czk = 0, fee_czk = 2246 WHERE external_id = 'apple:tx-clp'");
        $database->executeStatement("INSERT INTO revenue_payment (id, external_id, source, platform, kind, paid_at, amount, currency, amount_czk, fee_czk, subscription_ref, recorded_at) SELECT gen_uuid_v7(), 'apple:older', source, platform, kind, paid_at - INTERVAL '1 month', amount, currency, -amount_czk, -fee_czk, subscription_ref, recorded_at FROM revenue_payment WHERE external_id = 'apple:tx-clp'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EstimateStoreShares());
        self::assertSame(['country' => 'CL', 'tax_czk' => 2391, 'fee_czk' => 1888], $estimate());
        self::assertSame(['country' => 'CL', 'tax_czk' => -2391, 'fee_czk' => -1888], $database->fetchAssociative("SELECT country, tax_czk, fee_czk FROM revenue_payment WHERE external_id = 'apple:older'"), 'its country is the subscription\'s');
    }

    public function testAStripeRefundGivesBackItsShareOfTheTax(): void
    {
        FakeStripeRevenueReader::$payments = [
            new RevenuePaymentFacts('txn_taxed', RevenueSource::Stripe, RevenuePaymentKind::New, new DateTimeImmutable('2026-10-01'), 12100, 'CZK', 12100, 300, chargeRef: 'ch_taxed', taxCzk: 2100),
            self::payment('txn_half', RevenuePaymentKind::Refund, '2026-10-02', -6050, 'CZK', -6050, 0, null, 'ch_taxed'),
        ];
        $this->sync();

        self::assertSame(-1050, self::number(self::getContainer()->get(Connection::class)->fetchOne("SELECT tax_czk FROM revenue_payment WHERE external_id = 'txn_half'")));
    }

    public function testWebhookAndStoreSyncsStayInTheirLane(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $bus->dispatch(SyncRevenue::afterStoreSync(), [new TransportNamesStamp(['sync'])]);
        self::assertSame([], FakeStripeRevenueReader::$calls, 'a store sync never asks Stripe');
        CnbHttpMock::reset();

        $bus->dispatch(SyncRevenue::afterStripeEvent('sub_x'), [new TransportNamesStamp(['sync'])]);
        $bus->dispatch(SyncRevenue::afterStripeEvent(null), [new TransportNamesStamp(['sync'])]);
        self::assertSame(['subscription:sub_x', 'payments', 'payments'], FakeStripeRevenueReader::$calls, 'a webhook never lists every subscription');
        self::assertSame([], CnbHttpMock::$askedDays, 'nor asks the bank');
    }

    public function testASyncNeverHoldsUpAWebhookAndItsWritesTakeTurns(): void
    {
        // A sync can read for minutes: nothing may wait for it, only its short writes take turns
        self::assertNotContains(SerializedByLock::class, class_implements(SyncRevenue::class));

        foreach ([RecordRevenuePayments::class, RecordStripeSubscriptions::class, RecordExchangeRates::class, EstimateStoreShares::class] as $write) {
            self::assertContains(SerializedByLock::class, class_implements($write), $write);
        }
    }

    public function testOnlyAdminsSeeIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/admin/revenue');

        self::assertResponseStatusCodeSame(403);
    }

    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }

    private function sync(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SyncRevenue(), [new TransportNamesStamp(['sync'])]);
    }

    private static function number(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function text(string $text): string
    {
        return (string) preg_replace('~\s+~u', ' ', str_replace("\u{a0}", ' ', trim($text)));
    }

    private static function subscription(string $id, string $status, string $interval, int $unitAmount, string $currency, string $startedAt, bool $cancelling = false, null|string $trialEndsAt = null, null|string $endedAt = null): StripeSubscriptionFacts
    {
        return new StripeSubscriptionFacts(
            subscriptionId: $id,
            customerId: self::CUSTOMER,
            status: $status,
            priceLookupKey: 'puzzlership_' . ($interval === 'year' ? 'yearly' : 'monthly'),
            billingInterval: $interval,
            unitAmount: $unitAmount,
            currency: $currency,
            discountPercent: 0,
            startedAt: new DateTimeImmutable($startedAt),
            trialEndsAt: $trialEndsAt !== null ? new DateTimeImmutable($trialEndsAt) : null,
            cancelling: $cancelling,
            canceledAt: $endedAt !== null ? new DateTimeImmutable($endedAt) : null,
            endedAt: $endedAt !== null ? new DateTimeImmutable($endedAt) : null,
        );
    }

    private static function payment(string $id, RevenuePaymentKind $kind, string $paidAt, int $amount, string $currency, int $amountCzk, int $feeCzk, null|string $subscription, string $charge): RevenuePaymentFacts
    {
        return new RevenuePaymentFacts(
            externalId: $id,
            source: RevenueSource::Stripe,
            kind: $kind,
            paidAt: new DateTimeImmutable($paidAt),
            amount: $amount,
            currency: $currency,
            amountCzk: $amountCzk,
            feeCzk: $feeCzk,
            subscriptionRef: $subscription,
            chargeRef: $charge,
            stripeCustomerId: $kind->isMoneyBack() ? null : self::CUSTOMER,
        );
    }
}
