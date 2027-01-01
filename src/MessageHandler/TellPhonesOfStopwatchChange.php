<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\StopwatchChanged;
use SpeedPuzzling\Web\Events\StopwatchDeleted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\SendStopwatchCards;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Every change of a stopwatch passes here (domain events of the entity), in the request that made it: only there the
 * installation's cookie says which phone it was. The rest is worked out in the queue.
 */
readonly final class TellPhonesOfStopwatchChange
{
    public function __construct(
        private LiveCardPushSwitch $switch,
        private StopwatchRepository $stopwatchRepository,
        private RequestStack $requestStack,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function changed(StopwatchChanged $event): void
    {
        if ($this->switch->isOn) {
            try {
                $stopwatch = $this->stopwatchRepository->get($event->stopwatchId->toString());
            } catch (StopwatchNotFound) {
                // Changed and deleted in one go: the deletion tells the phones
                return;
            }

            // A card counts from the moment it is told: of a common start at 0, not at the tap some seconds before
            $this->send($stopwatch->id->toString(), $stopwatch->player->id->toString(), null, $stopwatch->beginsInMilliseconds($this->clock->now()));
        }
    }

    #[AsMessageHandler]
    public function deleted(StopwatchDeleted $event): void
    {
        if ($this->switch->isOn) {
            $this->send($event->stopwatchId->toString(), $event->playerId->toString(), LiveCardRevision::ofStopwatch($event->laps, false));
        }
    }

    private function send(string $stopwatchId, string $playerId, null|int $lastRevision, int $waitMilliseconds = 0): void
    {
        $request = $this->requestStack->getMainRequest();

        $this->messageBus->dispatch(
            new SendStopwatchCards($stopwatchId, $playerId, $request !== null ? PushInstallationCookie::read($request) : null, $lastRevision),
            // Not before the change is committed
            [new DispatchAfterCurrentBusStamp(), ...($waitMilliseconds > 0 ? [new DelayStamp($waitMilliseconds)] : [])],
        );
    }
}
