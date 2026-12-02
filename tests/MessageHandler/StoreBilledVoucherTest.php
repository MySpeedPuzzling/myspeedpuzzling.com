<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Message\ClaimVoucher;
use SpeedPuzzling\Web\Query\GetFreeTrialsEndingSoon;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Results\ClaimVoucherResult;
use SpeedPuzzling\Web\Tests\DataFixtures\MembershipFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\StoreBilling\StoreSnapshots;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreProjection;
use Stripe\StripeClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Review S1: a store-billed membership keeps its old Stripe id as history - vouchers never treat it as a Stripe
 * subscription, and the web trial's reminder never goes to a player whom a store bills now.
 */
final class StoreBilledVoucherTest extends KernelTestCase
{
    private \DateTimeImmutable $storePeriodEnd;

    protected function setUp(): void
    {
        // Any Stripe call is a failure here
        $stripe = $this->createStub(StripeClient::class);
        $stripe->method('__get')->willReturnCallback(static fn (string $name): never => self::fail('No Stripe call for a store-billed membership: ' . $name));
        self::getContainer()->set(StripeClient::class, $stripe);

        $this->storePeriodEnd = TestClock::now()->modify('+20 days');
    }

    public function testFreeMonthsStartAfterTheStorePeriodAndNeverCallStripe(): void
    {
        $this->billByAppStore(PlayerFixture::PLAYER_WITH_STRIPE);

        $result = $this->claim(PlayerFixture::PLAYER_WITH_STRIPE, VoucherFixture::VOUCHER_AVAILABLE_CODE);

        self::assertSame(StoreKind::AppStore, $result->billedByStore);
        $membership = $this->membershipOf(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertEquals($this->storePeriodEnd->modify('+1 month'), $membership->grantedUntil);
        self::assertTrue($membership->isManagedByAppStore(), 'the store still writes the subscription columns');
    }

    public function testALifetimeVoucherGrantsLifetimeAndTellsThePlayerToCancelInTheStore(): void
    {
        $this->billByAppStore(PlayerFixture::PLAYER_WITH_STRIPE);

        $result = $this->claim(PlayerFixture::PLAYER_WITH_STRIPE, VoucherFixture::VOUCHER_LIFETIME_AVAILABLE_CODE);

        self::assertSame(StoreKind::AppStore, $result->billedByStore);
        self::assertTrue($this->membershipOf(PlayerFixture::PLAYER_WITH_STRIPE)->hasLifetimeGrant());

        $subjects = array_map(static fn (object $email): string => $email instanceof \Symfony\Component\Mime\Email ? (string) $email->getSubject() : '', self::getMailerMessages());
        self::assertContains('Your lifetime membership – cancel your store subscription', $subjects);
    }

    public function testAPercentageVoucherWaitsForAWebSubscription(): void
    {
        $this->billByAppStore(PlayerFixture::PLAYER_WITH_STRIPE);

        $result = $this->claim(PlayerFixture::PLAYER_WITH_STRIPE, VoucherFixture::VOUCHER_PERCENTAGE_AVAILABLE_CODE);

        self::assertTrue($result->redirectToMembership, 'kept for a web subscription, not applied to the old Stripe one');
        self::assertNull($this->membershipOf(PlayerFixture::PLAYER_WITH_STRIPE)->stripeDiscountCouponId);
    }

    public function testTheWebTrialReminderSkipsAPlayerWhomAStoreBills(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $this->billByAppStore(PlayerFixture::PLAYER_WITH_STRIPE);
        // A web trial running out in two days, the Stripe history gone - only the store bills
        $connection->executeStatement(
            'UPDATE membership SET trial_ends_at = :endsAt, trial_started_at = :startedAt, stripe_subscription_id = NULL, granted_until = :endsAt WHERE id = :id',
            [
                'endsAt' => TestClock::now()->modify('+2 days')->format('Y-m-d H:i:s'),
                'startedAt' => TestClock::now()->modify('-8 days')->format('Y-m-d H:i:s'),
                'id' => MembershipFixture::MEMBERSHIP_ACTIVE,
            ],
        );

        $ids = self::getContainer()->get(GetFreeTrialsEndingSoon::class)->membershipIdsToRemind(TestClock::now());

        self::assertNotContains(MembershipFixture::MEMBERSHIP_ACTIVE, $ids);
    }

    private function billByAppStore(string $playerId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $membership = $this->membershipOf($playerId);
        $snapshot = StoreSnapshots::make(storeKey: '2000000000000555', expiresAt: $this->storePeriodEnd);
        $subscription = new StoreSubscription(Uuid::uuid7(), $snapshot->store, $snapshot->storeKey, TestClock::now(), $snapshot);
        $subscription->belongsTo($membership->player);
        $entityManager->persist($subscription);
        $membership->becomeStoreBilled($subscription, StoreProjection::of($subscription, true), TestClock::now());
        $entityManager->flush();
    }

    private function claim(string $playerId, string $code): ClaimVoucherResult
    {
        $result = self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new ClaimVoucher(playerId: $playerId, voucherCode: $code))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(ClaimVoucherResult::class, $result);

        return $result;
    }

    private function membershipOf(string $playerId): \SpeedPuzzling\Web\Entity\Membership
    {
        $membership = self::getContainer()->get(MembershipRepository::class)->getByPlayerId($playerId);
        self::getContainer()->get(EntityManagerInterface::class)->refresh($membership);

        return $membership;
    }
}
