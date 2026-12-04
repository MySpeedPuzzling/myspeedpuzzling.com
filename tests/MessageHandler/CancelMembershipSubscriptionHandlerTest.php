<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Message\CancelMembershipSubscription;
use SpeedPuzzling\Web\MessageHandler\CancelMembershipSubscriptionHandler;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\VoucherType;
use Symfony\Component\Clock\MockClock;

final class CancelMembershipSubscriptionHandlerTest extends TestCase
{
    private const string SUBSCRIPTION_ID = 'sub_test_ending';

    public function testVoucherUsedByTheEndedSubscriptionIsCleared(): void
    {
        $voucher = $this->createVoucher('coupon_10');
        $player = $this->createPlayer($voucher);
        $membership = $this->createMembership($player, discountCouponId: 'coupon_10');

        $this->createHandler($membership, $player)(new CancelMembershipSubscription(self::SUBSCRIPTION_ID));

        self::assertNull($player->claimedDiscountVoucher);
    }

    public function testVoucherClaimedForTheNextSubscriptionStays(): void
    {
        // Entered while the old monthly subscription was ending, to pay the yearly plan with it
        $voucher = $this->createVoucher('coupon_10');
        $player = $this->createPlayer($voucher);
        $membership = $this->createMembership($player, discountCouponId: null);

        $this->createHandler($membership, $player)(new CancelMembershipSubscription(self::SUBSCRIPTION_ID));

        self::assertSame($voucher, $player->claimedDiscountVoucher);
    }

    public function testVoucherWithoutStripeCouponStays(): void
    {
        // The coupon is created at the first checkout - a voucher without one never reached any subscription
        $voucher = $this->createVoucher(null);
        $player = $this->createPlayer($voucher);
        $membership = $this->createMembership($player, discountCouponId: null);

        $this->createHandler($membership, $player)(new CancelMembershipSubscription(self::SUBSCRIPTION_ID));

        self::assertSame($voucher, $player->claimedDiscountVoucher);
    }

    private function createHandler(Membership $membership, Player $player): CancelMembershipSubscriptionHandler
    {
        $membershipRepository = $this->createStub(MembershipRepository::class);
        $membershipRepository->method('getByStripeSubscriptionId')->willReturn($membership);

        $playerRepository = $this->createStub(PlayerRepository::class);
        $playerRepository->method('get')->willReturn($player);

        return new CancelMembershipSubscriptionHandler(
            membershipRepository: $membershipRepository,
            playerRepository: $playerRepository,
            clock: new MockClock(TestClock::now()),
            logger: new NullLogger(),
            billingWriter: $this->createStub(MembershipBillingWriter::class),
        );
    }

    private function createVoucher(null|string $stripeCouponId): Voucher
    {
        $voucher = new Voucher(
            id: Uuid::uuid7(),
            code: 'DISCOUNT10TEST01',
            monthsValue: null,
            validUntil: TestClock::now()->modify('+90 days'),
            createdAt: TestClock::now()->modify('-30 days'),
            voucherType: VoucherType::PercentageDiscount,
            percentageDiscount: 10,
            maxUses: 250,
        );

        if ($stripeCouponId !== null) {
            $voucher->setStripeCouponId($stripeCouponId);
        }

        return $voucher;
    }

    private function createPlayer(Voucher $voucher): Player
    {
        $player = new Player(
            id: Uuid::uuid7(),
            code: 'testplayer',
            userId: 'auth0|test',
            name: 'Test Player',
            registeredAt: TestClock::now(),
        );
        $player->claimDiscountVoucher($voucher);

        return $player;
    }

    private function createMembership(Player $player, null|string $discountCouponId): Membership
    {
        $membership = new Membership(
            id: Uuid::uuid7(),
            player: $player,
            createdAt: TestClock::now()->modify('-60 days'),
            stripeSubscriptionId: self::SUBSCRIPTION_ID,
        );
        $membership->stripeDiscountCouponId = $discountCouponId;

        return $membership;
    }
}
