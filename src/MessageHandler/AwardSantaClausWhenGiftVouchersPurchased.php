<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\GiftVouchersPurchased;
use SpeedPuzzling\Web\Message\AwardSantaClaus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AwardSantaClausWhenGiftVouchersPurchased
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(GiftVouchersPurchased $event): void
    {
        $this->messageBus->dispatch(new AwardSantaClaus($event->voucherPurchaseId->toString()));
    }
}
