<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\RoundStopwatchChanged;
use SpeedPuzzling\Web\Message\LookAtRoundCard;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The organiser pressed Start, Stop or Reset: one row in the queue is all their request does for the lock screens
 */
#[AsMessageHandler]
readonly final class LookAtRoundCardOnStopwatchChange
{
    public function __construct(
        private LiveCardPushSwitch $switch,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RoundStopwatchChanged $event): void
    {
        if ($this->switch->isOn) {
            // Not before the change is committed
            $this->messageBus->dispatch(new LookAtRoundCard($event->roundId->toString()), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
