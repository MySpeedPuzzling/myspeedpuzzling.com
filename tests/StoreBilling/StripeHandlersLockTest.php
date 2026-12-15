<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\CancelMembershipSubscription;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\MessageHandler\CancelMembershipSubscriptionHandler;
use SpeedPuzzling\Web\MessageHandler\UpdateMembershipSubscriptionHandler;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Services\StoreBilling\StoreDiscountAuthorization;
use SpeedPuzzling\Web\Tests\TestClock;
use Stripe\Customer;
use Stripe\Service\CustomerService;
use Stripe\Service\SubscriptionService;
use Stripe\StripeClient;
use Stripe\Subscription;
use Symfony\Component\Clock\MockClock;

/**
 * H §12.4 / §18.1: every Stripe writer of the subscription columns takes the membership row lock before it reads the
 * row - the in-app store records of the same player take the same lock (StoreSubscriptionSyncTest proves it holds).
 */
final class StripeHandlersLockTest extends TestCase
{
    public function testUpdateMembershipSubscriptionLocksTheRowFirst(): void
    {
        $membership = $this->membership();
        $repository = $this->createMock(MembershipRepository::class);
        $repository->method('getByStripeSubscriptionId')->willReturn($membership);
        $repository->expects(self::once())->method('lockForUpdate')->with($membership);

        $subscriptions = $this->createStub(SubscriptionService::class);
        $subscriptions->method('retrieve')->willReturn(Subscription::constructFrom([
            'id' => 'sub_lock',
            'status' => 'active',
            'customer' => 'cus_lock',
            'cancel_at_period_end' => false,
            'pause_collection' => null,
            'items' => ['data' => [['id' => 'si', 'current_period_end' => TestClock::now()->modify('+30 days')->getTimestamp()]]],
        ]));
        $customers = $this->createStub(CustomerService::class);
        $customers->method('retrieve')->willReturn(Customer::constructFrom(['id' => 'cus_lock', 'metadata' => ['player_id' => $membership->player->id->toString()]]));
        $stripe = $this->createStub(StripeClient::class);
        $stripe->method('__get')->willReturnCallback(static fn (string $name): mixed => match ($name) {
            'subscriptions' => $subscriptions,
            'customers' => $customers,
            default => null,
        });

        $handler = new UpdateMembershipSubscriptionHandler(
            stripeClient: $stripe,
            membershipRepository: $repository,
            logger: new NullLogger(),
            playerRepository: $this->createStub(PlayerRepository::class),
            clock: new MockClock(TestClock::now()),
            billingWriter: $this->writer($repository),
            storeBillingSettings: new StoreBillingSettings(true),
        );

        $handler(new UpdateMembershipSubscription('sub_lock'));
    }

    public function testCancelMembershipSubscriptionLocksTheRowFirst(): void
    {
        $membership = $this->membership();
        $repository = $this->createMock(MembershipRepository::class);
        $repository->method('getByStripeSubscriptionId')->willReturn($membership);
        $repository->expects(self::once())->method('lockForUpdate')->with($membership);

        $players = $this->createStub(PlayerRepository::class);
        $players->method('get')->willReturn($membership->player);

        $handler = new CancelMembershipSubscriptionHandler(
            membershipRepository: $repository,
            playerRepository: $players,
            clock: new MockClock(TestClock::now()),
            logger: new NullLogger(),
            billingWriter: $this->writer($repository),
        );

        $handler(new CancelMembershipSubscription('sub_lock'));

        self::assertEquals(TestClock::now(), $membership->endsAt);
    }

    private function membership(): Membership
    {
        $player = new Player(Uuid::uuid7(), 'lock', null, 'Lock', TestClock::now()->modify('-100 days'));

        return new Membership(Uuid::uuid7(), $player, TestClock::now()->modify('-50 days'), 'sub_lock', TestClock::now()->modify('+10 days'));
    }

    private function writer(MembershipRepository $repository): MembershipBillingWriter
    {
        return new MembershipBillingWriter($this->createStub(StoreSubscriptionRepository::class), $repository, new StoreBillingSettings(true), new NullLogger(), $this->createStub(StoreDiscountAuthorization::class));
    }
}
