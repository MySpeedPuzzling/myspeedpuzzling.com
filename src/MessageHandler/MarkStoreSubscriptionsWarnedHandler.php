<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StoreSubscriptionNotFound;
use SpeedPuzzling\Web\Message\MarkStoreSubscriptionsWarned;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkStoreSubscriptionsWarnedHandler
{
    public function __construct(
        private StoreSubscriptionRepository $storeSubscriptionRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkStoreSubscriptionsWarned $message): void
    {
        $now = $this->clock->now();

        foreach ($message->storeSubscriptionIds as $id) {
            try {
                $this->storeSubscriptionRepository->get($id)->markWarned($now);
            } catch (StoreSubscriptionNotFound) {
                continue;
            }
        }
    }
}
