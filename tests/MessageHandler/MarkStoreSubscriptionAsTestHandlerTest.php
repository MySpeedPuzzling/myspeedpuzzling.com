<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Message\MarkStoreSubscriptionAsTest;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Tests\StoreBilling\StoreSnapshots;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An admin marks a real-card test purchase as a test (admin page only) and takes the mark away - nothing else changes.
 */
final class MarkStoreSubscriptionAsTestHandlerTest extends KernelTestCase
{
    public function testMarksAndUnmarksWithoutTouchingTheStoreState(): void
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $snapshot = StoreSnapshots::make(storeKey: '2000000000000777');
        $subscription = new StoreSubscription(Uuid::uuid7(), $snapshot->store, $snapshot->storeKey, TestClock::now(), $snapshot);
        $entityManager->persist($subscription);
        $entityManager->flush();
        $id = $subscription->id->toString();
        $updatedAt = $subscription->updatedAt;

        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new MarkStoreSubscriptionAsTest($id, true));
        $entityManager->clear();

        $marked = $container->get(StoreSubscriptionRepository::class)->get($id);
        self::assertEquals(TestClock::now(), $marked->markedAsTestAt);
        self::assertSame(StoreEnvironment::Production, $marked->environment, 'the store\'s environment stays');
        self::assertSame(StoreSubscriptionState::Active, $marked->state);
        self::assertEquals($updatedAt, $marked->updatedAt, 'the list order stays');

        $bus->dispatch(new MarkStoreSubscriptionAsTest($id, false));
        $entityManager->clear();

        self::assertNull($container->get(StoreSubscriptionRepository::class)->get($id)->markedAsTestAt);
    }
}
