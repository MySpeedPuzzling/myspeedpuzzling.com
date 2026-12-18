<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StoreSubscriptionNotFound;
use SpeedPuzzling\Web\Message\MarkStoreSubscriptionAsTest;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkStoreSubscriptionAsTestHandler
{
    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StoreSubscriptionNotFound
     */
    public function __invoke(MarkStoreSubscriptionAsTest $message): void
    {
        $subscription = $this->storeSubscriptionRepository->get($message->storeSubscriptionId);

        if ($message->isTest) {
            $subscription->markAsTest($this->clock->now());
        } else {
            $subscription->unmarkAsTest();
        }
    }
}
