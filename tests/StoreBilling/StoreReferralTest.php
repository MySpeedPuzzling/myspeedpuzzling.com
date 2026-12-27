<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\AffiliatePayout;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ReferralRepository;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\CnbHttpMock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Value\ReferralSource;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * docs/features/referral-program.md "Store payments": a membership started in an app makes the player the affiliate's
 * supporter, and every store payment after it pays the affiliate 10 % of the price - once, and not when it is returned.
 */
final class StoreReferralTest extends KernelTestCase
{
    private const string BUYER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string KEY = '2000000000000001';

    private FakeStoreBillingGateway $apple;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, new FakeStoreBillingGateway(StoreKind::GooglePlay)]));
        $container->set(StripeSubscriptionLiveness::class, $this->createStub(StripeSubscriptionLiveness::class));
        CnbHttpMock::reset();
    }

    protected function tearDown(): void
    {
        CnbHttpMock::reset();
        parent::tearDown();
    }

    public function testAPurchaseInTheAppPaysTheOneWhoSentThePlayer(): void
    {
        $this->sentBy('player1');
        $this->subscribe();
        self::assertTrue($this->isSupporter(), 'from the start of the membership, a free trial included');

        $this->paid('tx-1', 'EUR', 6990, TestClock::now());
        $this->syncRevenue();
        $this->syncRevenue();

        $payout = $this->payout('apple:tx-1');
        self::assertNotNull($payout);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $payout->affiliatePlayer->id->toString());
        self::assertSame([699, 69, 'EUR'], [$payout->paymentAmountCents, $payout->payoutAmountCents, $payout->currency]);
        self::assertCount(1, $this->storePayouts(), 'once per payment, however often the ledger is synced');

        // The renewal a month later pays again
        $this->paid('tx-2', 'EUR', 6990, TestClock::now()->modify('+1 minute'));
        $this->syncRevenue();
        self::assertCount(2, $this->storePayouts());
    }

    public function testACurrencyWeDoNotPayOutInIsConvertedToEuro(): void
    {
        $this->sentBy('player1');
        $this->subscribe();
        // ¥1,000 is kept in whole yen - 10 % must not become a hundredth of it
        $this->paid('tx-jpy', 'JPY', 1_000_000, TestClock::now());
        $this->syncRevenue();

        $payout = $this->payout('apple:tx-jpy');
        self::assertNotNull($payout);
        self::assertSame('EUR', $payout->currency);
        self::assertGreaterThan(400, $payout->paymentAmountCents);
        self::assertLessThan(900, $payout->paymentAmountCents);
        self::assertSame(intdiv($payout->paymentAmountCents, 10), $payout->payoutAmountCents);
    }

    /** The bank's daily file has no Chilean peso: such a payment never reached the revenue (Sentry WEB-K6) */
    public function testACurrencyTheBankFixesOnceAMonthReachesTheLedger(): void
    {
        $this->subscribe();
        $this->paid('tx-clp', 'CLP', 5_490_000, TestClock::now());
        $this->syncRevenue();

        $database = self::getContainer()->get(Connection::class);
        $amount = static fn (): mixed => $database->fetchOne("SELECT amount_czk FROM revenue_payment WHERE external_id = 'apple:tx-clp'");
        self::assertSame(11869, $amount(), '5,490 pesos at 2.162 CZK per 100, in hellers');
        $lastMonth = TestClock::now()->modify('first day of last month')->format('Y-m');
        self::assertContains($lastMonth, CnbHttpMock::$askedDays);

        CnbHttpMock::$askedDays = [];
        $this->syncRevenue();
        self::assertSame([], CnbHttpMock::$askedDays, 'kept for the whole month, the bank is not asked every ten minutes');
        self::assertSame(11869, $amount());
    }

    public function testAReturnedPaymentTakesTheShareBackUnlessItWasPaidOut(): void
    {
        $this->sentBy('player1');
        $this->subscribe();
        $this->paid('tx-1', 'EUR', 6990, TestClock::now());
        $this->syncRevenue();
        self::assertNotNull($this->payout('apple:tx-1'));

        // The subscription remembers this first return for the rest of its life
        $this->rememberFirstRevocation(TestClock::now());
        $this->paid('tx-1', 'EUR', 6990, TestClock::now(), returnedAt: TestClock::now());
        $this->syncRevenue();
        self::assertNull($this->payout('apple:tx-1'));

        // Bought again: the old return is not this payment's
        $this->paid('tx-2', 'EUR', 6990, TestClock::now()->modify('+1 day'));
        $this->syncRevenue();
        self::assertNotNull($this->payout('apple:tx-2'));

        // …and returned again: only the transaction itself says so
        $this->paid('tx-2', 'EUR', 6990, TestClock::now()->modify('+1 day'), returnedAt: TestClock::now()->modify('+2 days'));
        $this->syncRevenue();
        self::assertNull($this->payout('apple:tx-2'));

        $this->paid('tx-3', 'EUR', 6990, TestClock::now()->modify('+3 days'));
        $this->syncRevenue();
        $paidOut = $this->payout('apple:tx-3');
        self::assertNotNull($paidOut);

        $paidOut->markAsPaid(TestClock::now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->paid('tx-3', 'EUR', 6990, TestClock::now()->modify('+3 days'), returnedAt: TestClock::now()->modify('+4 days'));
        $this->syncRevenue();
        self::assertNotNull($this->payout('apple:tx-3'), 'the money left - a person decides');
    }

    public function testWhatWasPaidBeforeAnybodySentThePlayerIsNobodys(): void
    {
        $this->subscribe();
        $this->paid('tx-1', 'EUR', 6990, TestClock::now()->modify('-1 day'));
        $this->syncRevenue();

        $this->sentBy('player1');
        $this->subscribe();
        self::assertFalse($this->isSupporter(), 'a link opened by somebody who is a member already changes nothing');

        // The membership ended and starts again: now somebody sent them
        $this->subscribe(StoreSubscriptionState::Expired);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE revenue_payment SET recorded_at = recorded_at - INTERVAL '1 day'");
        $this->subscribe();
        self::assertTrue($this->isSupporter());
        $this->syncRevenue();
        self::assertSame([], $this->storePayouts());
    }

    public function testATestPurchaseUsesUpNothing(): void
    {
        $this->sentBy('player1');
        $this->subscribe(environment: StoreEnvironment::Sandbox);

        self::assertFalse($this->isSupporter());
    }

    private function sentBy(string $code): void
    {
        $this->bus()->dispatch(new RememberReferral(self::BUYER, $code, ReferralSource::Link, TestClock::now()->modify('-1 hour')));
    }

    private function subscribe(StoreSubscriptionState $state = StoreSubscriptionState::Active, StoreEnvironment $environment = StoreEnvironment::Production): void
    {
        $token = self::getContainer()->get(PlayerRepository::class)->get(self::BUYER)->ensureStoreAccountToken()->toString();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->apple->answer(StoreSnapshots::make(state: $state, storeKey: self::KEY, accountToken: $token, environment: $environment));
        $this->bus()->dispatch(new SyncStoreSubscription(StoreKind::AppStore, self::KEY));
    }

    /** @param int $price thousandths, as Apple sends it */
    private function paid(string $transactionId, string $currency, int $price, DateTimeImmutable $at, null|DateTimeImmutable $returnedAt = null): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE store_subscription SET last_snapshot = :snapshot WHERE store_key = :key', [
            'snapshot' => json_encode(['transaction' => ['transactionId' => $transactionId, 'price' => $price, 'currency' => $currency, 'purchaseDate' => $at->getTimestamp() * 1000] + ($returnedAt !== null ? ['revocationDate' => $returnedAt->getTimestamp() * 1000] : [])], JSON_THROW_ON_ERROR),
            'key' => self::KEY,
        ]);
    }

    private function rememberFirstRevocation(DateTimeImmutable $at): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE store_subscription SET revoked_at = :at WHERE store_key = :key', [
            'at' => $at->format('Y-m-d H:i:s'),
            'key' => self::KEY,
        ]);
    }

    private function syncRevenue(): void
    {
        $this->bus()->dispatch(SyncRevenue::afterStoreSync(), [new TransportNamesStamp(['sync'])]);
    }

    private function isSupporter(): bool
    {
        return self::getContainer()->get(ReferralRepository::class)->isSomebodysSupporter(self::BUYER);
    }

    private function payout(string $externalId): null|AffiliatePayout
    {
        return self::getContainer()->get(AffiliatePayoutRepository::class)->findByStripeInvoiceId($externalId);
    }

    /** @return list<mixed> */
    private function storePayouts(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT stripe_invoice_id FROM affiliate_payout WHERE stripe_invoice_id LIKE 'apple:%'");
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
