<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Entity\VoucherClaim;
use SpeedPuzzling\Web\Message\ClaimVoucher;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Query\GetStoreSubscriptionNotices;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreProducts;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayProducts;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingGateways;
use SpeedPuzzling\Web\Services\StoreBilling\StoreDiscountAuthorization;
use SpeedPuzzling\Web\Services\StoreBilling\StripeSubscriptionLiveness;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeStoreBillingGateway;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use SpeedPuzzling\Web\Value\StoreRecordStatus;
use SpeedPuzzling\Web\Value\StoreSubscriptionConflict;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Discounted in-app products are public ids anybody can ask a store to sell (docs/features/mobile-apps/in-app-discounts.md
 * "Security"): only a player with a claimed voucher of exactly that percentage gets a membership for one. The fixture
 * voucher gives 20 %.
 */
final class StoreDiscountTest extends KernelTestCase
{
    private const string KEY = '2000000000000001';

    private FakeStoreBillingGateway $apple;
    private FakeStoreBillingGateway $google;
    private bool $stripeRunning = false;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->apple = new FakeStoreBillingGateway(StoreKind::AppStore);
        $this->google = new FakeStoreBillingGateway(StoreKind::GooglePlay);
        $container->set(StoreBillingGateways::class, new StoreBillingGateways([$this->apple, $this->google]));

        $liveness = $this->createStub(StripeSubscriptionLiveness::class);
        $liveness->method('isRunning')->willReturnCallback(fn (): bool => $this->stripeRunning);
        $container->set(StripeSubscriptionLiveness::class, $liveness);
    }

    /**
     * @return iterable<string, array{StoreKind}>
     */
    public static function stores(): iterable
    {
        yield 'App Store' => [StoreKind::AppStore];
        yield 'Google Play' => [StoreKind::GooglePlay];
    }

    #[DataProvider('stores')]
    public function testWithoutAVoucherADiscountedPurchaseGivesNoMembership(StoreKind $store): void
    {
        $result = $this->buy($store, PlayerFixture::PLAYER_REGULAR, 20);

        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $result->status);
        self::assertFalse($result->shouldAcknowledge);
        self::assertSame($store === StoreKind::GooglePlay, $result->shouldRevokeAndRefund, 'only Google lets us give the money back');
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(StoreSubscriptionConflict::DiscountNotAllowed, $this->ledger($store)->conflict);
    }

    #[DataProvider('stores')]
    public function testAVoucherOfAnotherPercentageDoesNotCount(StoreKind $store): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);

        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $this->buy($store, PlayerFixture::PLAYER_REGULAR, 90)->status);
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_REGULAR));
        self::assertNotNull($this->player(PlayerFixture::PLAYER_REGULAR)->claimedDiscountVoucher, 'their own discount is still there');
    }

    #[DataProvider('stores')]
    public function testTheVoucherOfThisPercentageGivesMembershipAndIsUsedUp(StoreKind $store): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);

        $result = $this->buy($store, PlayerFixture::PLAYER_REGULAR, 20);

        self::assertSame(StoreRecordStatus::Active, $result->status);
        self::assertSame($store === StoreKind::GooglePlay, $result->shouldAcknowledge);
        self::assertFalse($result->shouldRevokeAndRefund);
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));

        // No second discount from the same claim - on the web or anywhere else
        self::assertNull($this->player(PlayerFixture::PLAYER_REGULAR)->claimedDiscountVoucher);
        self::assertNotNull($this->ledger($store)->discountClaim?->appliedAt);
    }

    public function testTheDiscountStaysForEveryRenewalEvenAfterTheVoucherExpires(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);
        $this->voucherEnds('-1 year');

        self::assertSame(StoreRecordStatus::Active, $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20)->status);
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Google gives a resubscribe a new purchase token
     */
    public function testTheSamePlayerKeepsTheDiscountWithANewPurchase(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, 20, key: 'token-1');
        $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, 20, key: 'token-1', state: StoreSubscriptionState::Expired);
        $this->voucherEnds('-1 year');

        self::assertSame(StoreRecordStatus::Active, $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, 20, key: 'token-2')->status);
        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_PRIVATE, 20, key: 'token-3')->status);
    }

    public function testAnExpiredVoucherBuysNothingNew(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->voucherEnds('-8 days');

        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20)->status);
    }

    public function testAPurchaseConfirmedShortlyAfterTheVoucherExpiredCounts(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->voucherEnds('-1 day');

        self::assertSame(StoreRecordStatus::Active, $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20)->status, 'Ask to Buy waited for a parent');
    }

    /**
     * A player with a voucher buys, another account posts the same purchase from its app
     */
    public function testADiscountedPurchaseCannotBePassedToAnotherAccount(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);

        $result = $this->sync(StoreKind::AppStore, self::KEY, PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(StoreRecordStatus::OtherAccount, $result->status);
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_PRIVATE));
    }

    /**
     * An Apple chain lapses and is bought again from another MySpeedPuzzling account: the row moves with its claim on it
     */
    public function testAChainMovedToAnotherAccountLosesTheDiscount(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20, state: StoreSubscriptionState::Expired);

        $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf(PlayerFixture::PLAYER_PRIVATE), discountPercent: 20));
        $this->sync(StoreKind::AppStore, self::KEY, PlayerFixture::PLAYER_PRIVATE);

        self::assertFalse($this->isMember(PlayerFixture::PLAYER_PRIVATE));
        self::assertFalse($this->ledger(StoreKind::AppStore)->grantsAccess(acceptSandbox: true));
    }

    public function testATokenlessDiscountedPurchaseNeedsTheClaimersOwnVoucher(): void
    {
        $this->apple->answer(StoreSnapshots::make(accountToken: null, discountPercent: 20));
        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $this->sync(StoreKind::AppStore, self::KEY, PlayerFixture::PLAYER_REGULAR)->status);

        // Claimed later: the next sync lets them in and takes the flag away
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(StoreRecordStatus::Active, $this->sync(StoreKind::AppStore, self::KEY, PlayerFixture::PLAYER_REGULAR)->status);
        self::assertNull($this->ledger(StoreKind::AppStore)->conflict);
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Bought at 20 %, then the store reports the chain on a product of 90 %
     */
    public function testAChangeToABiggerDiscountEndsTheMembership(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));

        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 90)->status);
        self::assertFalse($this->isMember(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * A subscriber at the full price switches to a discounted product: refused and refunded, and the purchase before it
     * keeps the period it still has
     */
    public function testARefusedSwitchDoesNotEndTheSubscriptionBeforeIt(): void
    {
        $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, null, key: 'token-1');

        $this->google->answer(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'token-2', accountToken: $this->tokenOf(PlayerFixture::PLAYER_REGULAR), linkedStoreKey: 'token-1', acknowledged: false, discountPercent: 20));
        $refused = $this->sync(StoreKind::GooglePlay, 'token-2');
        self::assertSame(StoreRecordStatus::DiscountNotAllowed, $refused->status);
        self::assertTrue($refused->shouldRevokeAndRefund);

        self::assertSame(StoreRecordStatus::Active, $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_REGULAR, null, key: 'token-1')->status);
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * The row of a moved chain keeps the claim, so the player it belongs to gets the discount again
     */
    public function testAChainThatComesBackToTheVoucherHolderIsAllowedAgain(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);

        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_REGULAR] as $buyer) {
            $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20, state: StoreSubscriptionState::Expired);
            $this->apple->answer(StoreSnapshots::make(accountToken: $this->tokenOf($buyer), discountPercent: 20));
            $this->sync(StoreKind::AppStore, self::KEY, $buyer);
        }

        self::assertFalse($this->isMember(PlayerFixture::PLAYER_PRIVATE));
        self::assertTrue($this->isMember(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Somebody whose discounted subscription ended is offered the same discount again, not the full price
     */
    public function testALapsedSubscriberIsStillOfferedTheDiscount(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20, state: StoreSubscriptionState::Expired);
        $authorization = self::getContainer()->get(StoreDiscountAuthorization::class);

        self::assertSame(20, $authorization->voucherOf($this->player(PlayerFixture::PLAYER_REGULAR), TestClock::now())?->percentageDiscount);
        self::assertNull($authorization->voucherOf($this->player(PlayerFixture::PLAYER_PRIVATE), TestClock::now()));
    }

    public function testARefusedBuyerReadsWhyOnTheMembershipPage(): void
    {
        $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, 20);

        $notices = self::getContainer()->get(GetStoreSubscriptionNotices::class)->forPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $notices);
        self::assertTrue($notices[0]->isDiscountNotAllowed());
        self::assertFalse($notices[0]->isSecondPaidSubscription());
    }

    public function testAPurchaseNextToStripeKeepsTheVoucher(): void
    {
        $this->stripeRunning = true;
        $this->claimRow(PlayerFixture::PLAYER_WITH_STRIPE);

        $result = $this->buy(StoreKind::GooglePlay, PlayerFixture::PLAYER_WITH_STRIPE, 20);

        self::assertSame(StoreRecordStatus::StripeAlive, $result->status);
        self::assertTrue($result->shouldRevokeAndRefund);
        self::assertNotNull($this->player(PlayerFixture::PLAYER_WITH_STRIPE)->claimedDiscountVoucher);
    }

    public function testTheStandardProductsNeedNoVoucherAndLeaveItAlone(): void
    {
        $this->claim(PlayerFixture::PLAYER_REGULAR);

        self::assertSame(StoreRecordStatus::Active, $this->buy(StoreKind::AppStore, PlayerFixture::PLAYER_REGULAR, null)->status);
        self::assertNotNull($this->player(PlayerFixture::PLAYER_REGULAR)->claimedDiscountVoucher);
    }

    public function testOnlyExactProductIdsAreDiscounts(): void
    {
        self::assertSame(MembershipPlan::Yearly, AppStoreProducts::plan('com.myspeedpuzzling.membership.yearly.d5'));
        self::assertSame(5, AppStoreProducts::discountPercent('com.myspeedpuzzling.membership.yearly.d5'));
        self::assertSame(MembershipPlan::Monthly, GooglePlayProducts::plan('membership.d20', 'monthly'));
        self::assertSame(20, GooglePlayProducts::discountPercent('membership.d20'));
        self::assertNull(AppStoreProducts::discountPercent(AppStoreProducts::MONTHLY));
        self::assertNull(GooglePlayProducts::discountPercent(GooglePlayProducts::PRODUCT_ID));

        // A spelling that counted as the plan but not as a discount would be a way around the voucher
        foreach (['.d0', '.d05', '.d100', '.d20.d20', '.d20x', ".d20\n", '.D20', '-d20'] as $suffix) {
            self::assertNull(AppStoreProducts::plan(AppStoreProducts::MONTHLY . $suffix), $suffix);
        }

        foreach (['.d0', '.d05', '.d100', '.d20.d20', '.d20x', ".d20\n", '.D20', '-d20'] as $suffix) {
            self::assertNull(GooglePlayProducts::plan(GooglePlayProducts::PRODUCT_ID . $suffix, 'monthly'), $suffix);
        }
    }

    private function buy(StoreKind $store, string $playerId, null|int $percent, string $key = self::KEY, StoreSubscriptionState $state = StoreSubscriptionState::Active): StoreRecordResult
    {
        $gateway = $store === StoreKind::AppStore ? $this->apple : $this->google;
        $gateway->answer(StoreSnapshots::make(state: $state, store: $store, storeKey: $key, accountToken: $this->tokenOf($playerId), acknowledged: false, discountPercent: $percent));

        return $this->sync($store, $key);
    }

    private function sync(StoreKind $store, string $storeKey, null|string $claimingPlayerId = null): StoreRecordResult
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(new SyncStoreSubscription($store, $storeKey, claimingPlayerId: $claimingPlayerId));
        $result = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StoreRecordResult::class, $result);

        return $result;
    }

    private function claim(string $playerId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimVoucher($playerId, VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE));
    }

    /** Without Stripe's coupon calls of the handler */
    private function claimRow(string $playerId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $this->player($playerId);
        $voucher = $this->voucher();
        $entityManager->persist(new VoucherClaim(Uuid::uuid7(), $voucher, $player, TestClock::now()));
        $player->claimDiscountVoucher($voucher);
        $entityManager->flush();
    }

    private function voucherEnds(string $when): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE voucher SET valid_until = :until WHERE id = :id',
            ['until' => TestClock::now()->modify($when)->format('Y-m-d H:i:s'), 'id' => VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function voucher(): Voucher
    {
        $voucher = self::getContainer()->get(EntityManagerInterface::class)->find(Voucher::class, VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE);
        self::assertNotNull($voucher);

        return $voucher;
    }

    private function player(string $playerId): Player
    {
        return self::getContainer()->get(PlayerRepository::class)->get($playerId);
    }

    private function tokenOf(string $playerId): string
    {
        $token = $this->player($playerId)->ensureStoreAccountToken()->toString();
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $token;
    }

    private function membershipOf(string $playerId): null|Membership
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getRepository(Membership::class)->findOneBy(['player' => $playerId]);
    }

    private function isMember(string $playerId): bool
    {
        $row = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT 1 FROM membership WHERE player_id = :player AND (ends_at IS NULL OR ends_at > :now) AND (billing_period_ends_at > :now OR granted_until > :now)',
            ['player' => $playerId, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
        );

        return $row !== false;
    }

    private function ledger(StoreKind $store): StoreSubscription
    {
        $subscription = self::getContainer()->get(EntityManagerInterface::class)->getRepository(StoreSubscription::class)->findOneBy(['store' => $store, 'storeKey' => self::KEY]);
        self::assertNotNull($subscription);

        return $subscription;
    }
}
