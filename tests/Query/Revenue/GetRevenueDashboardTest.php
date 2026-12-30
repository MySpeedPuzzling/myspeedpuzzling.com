<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueDashboard;
use SpeedPuzzling\Web\Results\Revenue\MrrGrowth;
use SpeedPuzzling\Web\Results\Revenue\RevenueSplit;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/revenue.md "The rules": who pays when, what is new, who came back, and that every number adds up. A month
 * costs 200 crowns here and a tenth of it are fees, so every subscription brings 180 a month.
 */
final class GetRevenueDashboardTest extends KernelTestCase
{
    private const string NOW = '2026-12-20 12:00';

    private Connection $database;
    private GetRevenueDashboard $dashboard;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->dashboard = self::getContainer()->get(GetRevenueDashboard::class);
    }

    public function testStartedAndEndedMakeTheGrowth(): void
    {
        $this->web('sub_long', '2026-08-05');
        $this->pay('sub_long', ['2026-08-05', '2026-09-05', '2026-10-05', '2026-11-05', '2026-12-05']);
        $this->web('sub_year', '2026-12-02', interval: 'year');
        $this->pay('sub_year', ['2026-12-02'], interval: 'year');
        $this->web('sub_gone', '2026-10-10', status: 'canceled', ended: '2026-12-10');
        $this->pay('sub_gone', ['2026-10-10', '2026-11-10']);
        // Began and ended in one month: counts in both
        $this->web('sub_short', '2026-12-01 09:00', status: 'canceled', ended: '2026-12-15');
        $this->pay('sub_short', ['2026-12-01 09:00']);
        // Cancelled but paid up: in the MRR until it really ends
        $this->web('sub_leaving', '2026-11-25', cancelling: true);
        $this->pay('sub_leaving', ['2026-11-25']);
        // Stripe still tries to charge it
        $this->web('sub_trouble', '2026-11-18', status: 'past_due');
        $this->pay('sub_trouble', ['2026-11-18']);
        // Gave up without an end: over when its paid month was
        $this->web('sub_unpaid', '2026-10-25', status: 'unpaid');
        $this->pay('sub_unpaid', ['2026-10-25']);
        $this->web('sub_trial', '2026-12-18', status: 'trialing', trialEnds: '2026-12-28');
        $this->web('sub_trial_over', '2026-12-03', status: 'canceled', trialEnds: '2026-12-10', ended: '2026-12-10');

        $mrr = $this->mrrThatAddsUp();

        self::assertSame(4 * 180, $mrr->now, 'long, a twelfth of the year, leaving and trouble');
        self::assertSame(4 * 180, $mrr->atMonthStart, 'long, gone, leaving and trouble');
        self::assertSame([2, 360], [$mrr->startedCount, $mrr->started]);
        self::assertSame([2, -360], [$mrr->endedCount, $mrr->ended], 'a free trial that never paid takes nothing away');
        self::assertSame(180, $mrr->lastMonthByNow, 'by 20 November: only trouble had begun, unpaid ended and leaving began after it');
        self::assertSame([4, 1, 180, 1], [$mrr->paying, $mrr->wontRenew, $mrr->wontRenewAmount, $mrr->trouble]);
        self::assertSame([1, 0], [$mrr->trials, $mrr->onFreeMonths]);

        $span = $this->dashboard->subscriptions(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-20'));
        self::assertSame([4, 2, 2], [$span->new(), $span->paidAtOnce, $span->freeTrials]);
        self::assertSame([3, 1], [$span->ended(), $span->endedFreeTrials]);
    }

    public function testFreeMonthsOfAVoucherAreNeitherAnEndNorAComeback(): void
    {
        // Its free months began when the paid one was over
        $this->web('sub_free', '2026-10-10', status: 'trialing', trialEnds: '2027-02-10', player: PlayerFixture::PLAYER_REGULAR);
        $this->pay('sub_free', ['2026-10-10', '2026-11-10'], player: PlayerFixture::PLAYER_REGULAR);
        $this->voucher(PlayerFixture::PLAYER_REGULAR, '2026-12-10', '2027-02-10');
        // A paid year ran on before them
        $this->web('sub_free_year', '2025-11-15', status: 'trialing', interval: 'year', trialEnds: '2027-01-15', player: PlayerFixture::PLAYER_PRIVATE);
        $this->pay('sub_free_year', ['2025-11-15'], interval: 'year', player: PlayerFixture::PLAYER_PRIVATE);
        $this->voucher(PlayerFixture::PLAYER_PRIVATE, '2026-11-15', '2027-01-15');
        // Free from October on, by a voucher that did not keep its period, and paying again
        $this->web('sub_paying_again', '2026-08-05', trialEnds: '2026-12-05', player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->pay('sub_paying_again', ['2026-08-05', '2026-09-05', '2026-12-05 01:00'], player: PlayerFixture::PLAYER_WITH_STRIPE);

        $mrr = $this->mrrThatAddsUp();
        self::assertSame([180, 180], [$mrr->now, $mrr->atMonthStart], 'one began its free months, one is out of them');
        self::assertSame([0, 0, 0], [$mrr->startedCount, $mrr->endedCount, $mrr->freeMonths]);
        self::assertSame([1, 2, 0], [$mrr->paying, $mrr->onFreeMonths, $mrr->trials]);

        self::assertSame(180, $this->mrrThatAddsUp('2026-12-08 12:00')->freeMonths, 'paying again');
        self::assertSame(-180, $this->mrrThatAddsUp('2026-11-20 12:00')->freeMonths, 'the year was over');

        $december = $this->december();
        self::assertSame([0, 1, 0], [$december->newCount, $december->renewalsCount, $december->cameBack]);
    }

    public function testFreeMonthsBelongToTheSubscriptionPaidBeforeThem(): void
    {
        // Its paid month was over when the voucher's months began; the player subscribed again and paid within them
        $this->web('sub_stopped', '2026-10-10', status: 'canceled', ended: '2026-11-10');
        $this->pay('sub_stopped', ['2026-10-10']);
        $this->voucher(PlayerFixture::PLAYER_WITH_STRIPE, '2026-11-10', '2027-02-10');
        $this->web('sub_again', '2026-12-02');
        $this->pay('sub_again', ['2026-12-02']);

        $mrr = $this->mrrThatAddsUp();
        self::assertSame([180, 1, 0], [$mrr->now, $mrr->paying, $mrr->onFreeMonths]);
        self::assertSame(1, $this->december()->cameBack);
        self::assertSame($mrr->now, $this->dashboard->mrr(new DateTimeImmutable('2026-12-20 13:00', new DateTimeZone('Europe/Prague')))->now, 'a moment is a moment in any zone');
    }

    public function testTheFirstPaymentIsNewWhateverStripeCallsIt(): void
    {
        $this->web('sub_after_trial', '2026-11-28', trialEnds: '2026-12-08');
        $this->pay('sub_after_trial', ['2026-12-08 00:10'], kinds: ['renewal']);
        // Somebody who had paid for an earlier subscription
        $this->web('sub_first', '2026-05-01', status: 'canceled', ended: '2026-07-01');
        $this->pay('sub_first', ['2026-05-01', '2026-06-01']);
        $this->web('sub_second', '2026-12-04');
        $this->pay('sub_second', ['2026-12-04']);
        // The web's plan change is a payment of the same subscription
        $this->web('sub_changed', '2026-10-06', interval: 'year', player: PlayerFixture::PLAYER_PRIVATE);
        $this->pay('sub_changed', ['2026-10-06'], player: PlayerFixture::PLAYER_PRIVATE);
        $this->pay('sub_changed', ['2026-12-06'], kinds: ['change'], interval: 'year', player: PlayerFixture::PLAYER_PRIVATE);

        $december = $this->december();
        self::assertSame([2, 360], [$december->newCount, $december->new]);
        self::assertSame(2, $december->cameBack, 'both are of the player who paid in May');
        self::assertSame([1, 2160, 1], [$december->renewalsCount, $december->renewals, $december->planChanges]);
        self::assertSame(2800, $december->playersPaid);
        self::assertSame(['web' => 2520, 'ios' => 0, 'android' => 0], $december->platforms);

        self::assertSame(2, $this->mrrThatAddsUp()->startedCount, 'the card counts the same first payments');
        $kinds = array_column($this->dashboard->latestPayments(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-20')), 'kind');
        self::assertSame(['new', 'change', 'new'], $kinds, 'and the list says the same');
    }

    public function testAGoogleTokenThatReplacedAnotherGoesOnWithIt(): void
    {
        $old = $this->store('google_play', 'key-old', '2026-11-03', state: 'expired', ended: '2026-12-03');
        $new = $this->store('google_play', 'key-new', '2026-12-03', plan: 'puzzlership_yearly', replaces: 'key-old');
        $this->pay($old, ['2026-11-03'], source: 'google_play');
        $this->pay($new, ['2026-12-03'], source: 'google_play', interval: 'year');

        $mrr = $this->mrrThatAddsUp();
        self::assertSame([180, 180, 1], [$mrr->now, $mrr->platforms['android'], $mrr->paying]);
        self::assertSame([0, 0], [$mrr->startedCount, $mrr->endedCount]);

        $december = $this->december();
        self::assertSame([0, 1, 1], [$december->newCount, $december->renewalsCount, $december->planChanges]);
    }

    public function testAStoreSubscriptionThatPaysAgainAfterAPauseCameBack(): void
    {
        // Apple keeps one row for all of it
        $back = $this->store('app_store', 'key-back', '2026-06-01', player: PlayerFixture::PLAYER_REGULAR);
        $this->pay($back, ['2026-06-01', '2026-12-05'], source: 'app_store', player: PlayerFixture::PLAYER_REGULAR);
        // Paid late, within the days Apple keeps trying
        $late = $this->store('app_store', 'key-late', '2026-09-20', player: PlayerFixture::PLAYER_PRIVATE);
        $this->pay($late, ['2026-09-20', '2026-12-10'], source: 'app_store', player: PlayerFixture::PLAYER_PRIVATE);
        // The store still tries to charge it: the end it noted once says nothing
        $retry = $this->store('app_store', 'key-retry', '2026-11-12', state: 'billing_retry', ended: '2026-12-12', player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->pay($retry, ['2026-11-12'], source: 'app_store', player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->store('app_store', 'key-trial', '2026-12-19', offer: 'free_trial', player: PlayerFixture::PLAYER_WITH_FAVORITES);

        $mrr = $this->mrrThatAddsUp();
        self::assertSame([3, 1, 1], [$mrr->paying, $mrr->trouble, $mrr->trials]);
        self::assertSame([1, 0], [$mrr->startedCount, $mrr->endedCount]);

        $december = $this->december();
        self::assertSame([1, 1, 1], [$december->newCount, $december->cameBack, $december->renewalsCount]);

        $july = $this->dashboard->subscriptions(new DateTimeImmutable('2026-07-01'), new DateTimeImmutable('2026-07-31'));
        self::assertSame(1, $july->ended(), 'its first round ended when the paid month was over');
    }

    public function testMoneyBackVouchersAndStripesInvoicesStandApart(): void
    {
        $this->web('sub_long', '2026-11-05');
        $this->pay('sub_long', ['2026-11-05', '2026-12-05']);
        $this->money('gift', 'voucher', '2026-12-06', 45000, 0, 1500);
        $this->money('back', 'refund', '2026-12-07', -20000, 0, 0);
        $this->money('lost', 'dispute', '2026-12-08', -20000, 0, 35000);
        $this->money('own', 'fee', '2026-12-02', 0, 0, 1200);
        $this->money('apple', 'other', '2026-12-09', 12100, 2100, 1500, 'app_store');

        $december = $this->december();
        self::assertSame([180, 435 + 85, -750, -12], [$december->renewals, $december->once, $december->moneyBack, $december->ownFees]);
        self::assertSame(180 + 435 + 85 - 750 - 12, $december->total);
        self::assertSame([1, 1, 1, 1], [$december->vouchersCount, $december->otherCount, $december->refundsCount, $december->disputesCount]);
        self::assertSame([3, 200 + 450 + 121], [$december->paymentsCount(), $december->playersPaid], 'money back is not taken off it');
        self::assertSame(85, $december->platforms['ios']);
        self::assertSame(180, $this->mrrThatAddsUp()->now, 'none of it is in the MRR');

        self::assertCount(5, $this->dashboard->latestPayments(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-31')), 'Stripe\'s invoice is no payment row');
    }

    public function testMonthsBeginInPrague(): void
    {
        // 00:30 on 1 December in Prague
        $this->web('sub_midnight', '2026-11-30 23:30');
        $this->pay('sub_midnight', ['2026-11-30 23:30']);

        $mrr = $this->mrrThatAddsUp();
        self::assertSame([0, 180, 1], [$mrr->atMonthStart, $mrr->now, $mrr->startedCount]);
        self::assertSame(1, $this->december()->newCount);
        self::assertSame(180_00, $this->dashboard->days(new DateTimeImmutable('2026-12-01'))['2026-12-01']['web_czk']);
    }

    public function testAnOldPriceTakesTheShareOfItsLastPayment(): void
    {
        // The price rose to 300 after the last payment of 200, half of which were fees
        $this->web('sub_raised', '2026-11-05', price: 30000);
        $this->money('raised', 'new', '2026-11-05', 20000, 0, 10000, ref: 'sub_raised');

        self::assertSame(150, $this->mrrThatAddsUp()->now, 'today\'s price, and the share that reached us');
    }

    /**
     * The card's parts, and the same numbers in "Month by month"
     */
    private function mrrThatAddsUp(string $now = self::NOW): MrrGrowth
    {
        $now = new DateTimeImmutable($now, new DateTimeZone('UTC'));
        $mrr = $this->dashboard->mrr($now);

        self::assertSame($mrr->growth, $mrr->now - $mrr->atMonthStart);
        self::assertSame($mrr->growth, $mrr->started + $mrr->ended + $mrr->freeMonths);
        self::assertSame($mrr->now, array_sum($mrr->platforms));

        $months = $this->dashboard->months($now->modify('first day of -3 months'), $now);
        self::assertCount(4, $months);
        $current = $months[3];
        self::assertSame($now->format('Y-m'), $current->month->format('Y-m'));
        self::assertSame([$mrr->now, $mrr->growth, $mrr->paying], [$current->mrr, $current->growth(), $current->paying], 'card and months say the same');

        foreach ($months as $month) {
            self::assertEquals($this->dashboard->revenue($month->month, $month->month->modify('last day of this month')), $month->revenue);
            $split = $month->revenue;
            self::assertSame($split->total, $split->new + $split->renewals + $split->once + $split->moneyBack + $split->ownFees);
        }

        return $mrr;
    }

    private function december(): RevenueSplit
    {
        return $this->dashboard->revenue(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-31'));
    }

    private function web(string $id, string $started, string $status = 'active', string $interval = 'month', null|int $price = null, null|string $trialEnds = null, null|string $ended = null, bool $cancelling = false, string $player = PlayerFixture::PLAYER_WITH_STRIPE): void
    {
        $this->database->insert('stripe_subscription_record', [
            'id' => Uuid::uuid7()->toString(),
            'stripe_subscription_id' => $id,
            'stripe_customer_id' => 'cus_' . $id,
            'status' => $status,
            'billing_interval' => $interval,
            'unit_amount' => $price ?? ($interval === 'year' ? 240000 : 20000),
            'currency' => 'CZK',
            'discount_percent' => 0,
            'started_at' => $started,
            'trial_ends_at' => $trialEnds,
            'cancelling' => $cancelling ? 'true' : 'false',
            'ended_at' => $ended,
            'synced_at' => self::NOW,
            'player_id' => $player,
        ]);
    }

    private function store(string $store, string $key, string $created, string $state = 'active', string $plan = 'puzzlership_monthly', null|string $ended = null, null|string $replaces = null, null|string $offer = null, string $player = PlayerFixture::PLAYER_REGULAR): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('store_subscription', [
            'id' => $id,
            'store' => $store,
            'store_key' => $key,
            'linked_store_key' => $replaces,
            'environment' => 'production',
            'player_id' => $player,
            'product_id' => 'x',
            'plan' => $plan,
            'state' => $state,
            'auto_renew' => 'true',
            'offer_phase' => $offer,
            'ended_seen_at' => $ended,
            'created_at' => $created,
            'updated_at' => $created,
            'last_synced_at' => $created,
        ]);

        return $id;
    }

    /**
     * @param list<string> $days
     * @param list<string> $kinds the first is "new" and the others renewals unless said otherwise
     */
    private function pay(string $ref, array $days, array $kinds = [], string $source = 'stripe', string $interval = 'month', string $player = PlayerFixture::PLAYER_WITH_STRIPE): void
    {
        $amount = $interval === 'year' ? 240000 : 20000;

        foreach ($days as $index => $day) {
            $this->money($ref . $day, $kinds[$index] ?? ($index === 0 ? 'new' : 'renewal'), $day, $amount, 0, intdiv($amount, 10), $source, $ref, $interval, $player);
        }
    }

    private function money(string $id, string $kind, string $day, int $amount, int $tax, int $fee, string $source = 'stripe', null|string $ref = null, null|string $interval = null, null|string $player = null): void
    {
        $this->database->insert('revenue_payment', [
            'id' => Uuid::uuid7()->toString(),
            'external_id' => $id,
            'source' => $source,
            'platform' => ['stripe' => 'web', 'app_store' => 'ios', 'google_play' => 'android'][$source],
            'kind' => $kind,
            'paid_at' => $day,
            'amount' => $amount,
            'currency' => 'CZK',
            'amount_czk' => $amount,
            'tax_czk' => $tax,
            'fee_czk' => $fee,
            'billing_interval' => $interval,
            'subscription_ref' => $ref,
            'recorded_at' => $day,
            'player_id' => $player,
        ]);
    }

    private function voucher(string $player, string $from, string $to): void
    {
        $this->database->insert('voucher', [
            'id' => Uuid::uuid7()->toString(),
            'code' => strtoupper(substr(md5($player . $from), 0, 12)),
            'months_value' => 2,
            'valid_until' => '2027-12-31',
            'created_at' => $from,
            'used_at' => $from,
            'used_by_id' => $player,
            'free_period_starts_at' => $from,
            'free_period_ends_at' => $to,
        ]);
    }
}
