<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\MembershipNotice;
use SpeedPuzzling\Web\Results\PlayerMembership;
use SpeedPuzzling\Web\Results\StoreSubscriptionNotice;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LifetimeMembership;
use SpeedPuzzling\Web\Value\MembershipNoticeKind;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

final class MembershipNoticeTest extends TestCase
{
    /**
     * Everything is true at once; what stands first is solved, then the next one takes its place
     */
    public function testTheMostImportantOneStandsThereAndTheNextOnceItIsSolved(): void
    {
        $true = [self::pending(StoreKind::AppStore), self::refused(StoreKind::AppStore), self::second(StoreKind::AppStore)];
        $shown = [];

        foreach ([StoreSubscriptionState::Grace, StoreSubscriptionState::Active] as $state) {
            $shown[] = MembershipNotice::choose($true, self::billedBy(StoreKind::AppStore, $state), null)?->kind;
        }

        array_pop($true);
        $shown[] = MembershipNotice::choose($true, null, null)?->kind;
        array_pop($true);
        $shown[] = MembershipNotice::choose($true, null, null)?->kind;
        array_pop($true);

        self::assertSame(MembershipNoticeKind::cases(), $shown);
        self::assertNull(MembershipNotice::choose($true, null, null));
    }

    /**
     * @return iterable<string, array{null|StoreSubscriptionNotice, null|PlayerMembership, null|StoreKind, null|MembershipNoticeKind, null|StoreKind}>
     */
    public static function places(): iterable
    {
        $retried = self::billedBy(StoreKind::GooglePlay, StoreSubscriptionState::BillingRetry);

        yield 'a payment problem on the web' => [null, $retried, null, MembershipNoticeKind::PaymentProblem, StoreKind::GooglePlay];
        yield 'in the app of its store' => [null, $retried, StoreKind::GooglePlay, MembershipNoticeKind::PaymentProblem, StoreKind::GooglePlay];
        yield 'in the other app, which cannot solve it' => [null, $retried, StoreKind::AppStore, null, null];
        yield 'a paid subscription' => [null, self::billedBy(StoreKind::GooglePlay, StoreSubscriptionState::Active), null, null, null];
        yield 'membership for life' => [null, self::billedBy(StoreKind::GooglePlay, StoreSubscriptionState::Grace, lifetime: true), null, null, null];
        yield 'a second subscription in the other app, without the name' => [self::second(StoreKind::GooglePlay), null, StoreKind::AppStore, MembershipNoticeKind::SecondSubscription, null];
        yield 'a refused discount in the other app' => [self::refused(StoreKind::GooglePlay), null, StoreKind::AppStore, null, null];
        yield 'a waiting purchase in the other app, without the name' => [self::pending(StoreKind::GooglePlay), null, StoreKind::AppStore, MembershipNoticeKind::PurchasePending, null];
    }

    #[DataProvider('places')]
    public function testWhatAnAppMaySay(null|StoreSubscriptionNotice $subscription, null|PlayerMembership $membership, null|StoreKind $appStore, null|MembershipNoticeKind $kind, null|StoreKind $store): void
    {
        $notice = MembershipNotice::choose($subscription === null ? [] : [$subscription], $membership, $appStore);

        self::assertSame($kind, $notice?->kind);
        self::assertSame($store, $notice?->store);
    }

    /**
     * The web's button: everything is solved in the store's subscriptions, only a waiting purchase is not
     */
    public function testOnlyAWaitingPurchaseLeadsNowhere(): void
    {
        self::assertTrue(MembershipNotice::choose([], self::billedBy(StoreKind::AppStore, StoreSubscriptionState::Grace), null)?->leadsToStore());
        self::assertTrue(MembershipNotice::choose([self::second(StoreKind::AppStore)], null, null)?->leadsToStore());
        self::assertTrue(MembershipNotice::choose([self::refused(StoreKind::AppStore)], null, null)?->leadsToStore());
        self::assertFalse(MembershipNotice::choose([self::pending(StoreKind::AppStore)], null, null)?->leadsToStore());
    }

    /**
     * Another store's silent problem does not hide what this app can say
     */
    public function testWhatAnAppMayNotSayGivesWay(): void
    {
        $notice = MembershipNotice::choose([self::refused(StoreKind::GooglePlay), self::pending(StoreKind::AppStore)], null, StoreKind::AppStore);

        self::assertSame(MembershipNoticeKind::PurchasePending, $notice?->kind);
    }

    private static function pending(StoreKind $store): StoreSubscriptionNotice
    {
        return new StoreSubscriptionNotice($store, true, null);
    }

    private static function second(StoreKind $store): StoreSubscriptionNotice
    {
        return new StoreSubscriptionNotice($store, false, StoreSubscriptionConflict::StripeAlive);
    }

    private static function refused(StoreKind $store): StoreSubscriptionNotice
    {
        return new StoreSubscriptionNotice($store, false, StoreSubscriptionConflict::DiscountNotAllowed);
    }

    private static function billedBy(StoreKind $store, StoreSubscriptionState $state, bool $lifetime = false): PlayerMembership
    {
        return new PlayerMembership(
            stripeSubscriptionId: null,
            endsAt: null,
            billingPeriodEndsAt: TestClock::now()->modify('+20 days'),
            grantedUntil: $lifetime ? LifetimeMembership::grantedUntil() : null,
            billingSource: $store->billingSource(),
            storeSubscriptionState: $state,
        );
    }
}
