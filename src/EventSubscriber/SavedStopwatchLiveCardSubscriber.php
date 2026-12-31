<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Services\LiveCard\EndedLiveCards;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * "Done! Add a time" saved in an app that shows the stopwatch on the lock screen: its card goes with the page that follows. Asked
 * from outside, the save itself (PuzzleAddController) knows nothing of cards; only a stopwatch that really is finished counts -
 * the same form can save a puzzle without its time, and the stopwatch goes on.
 */
final readonly class SavedStopwatchLiveCardSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private PlatformDetector $platformDetector,
        private GetStopwatch $getStopwatch,
        private EndedLiveCards $endedLiveCards,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');
        $stopwatchId = $request->attributes->get('stopwatchId');

        if (
            $event->isMainRequest() === false
            || $route !== 'finish_stopwatch'
            || is_string($stopwatchId) === false
            || $request->isMethod('POST') === false
            || $event->getResponse()->isRedirection() === false
            || $this->platformDetector->hasBridgeComponent(PlatformDetector::LIVE_CARD_COMPONENT) === false
        ) {
            return;
        }

        try {
            $isFinished = $this->getStopwatch->byId($stopwatchId)->status === StopwatchStatus::Finished;
        } catch (StopwatchNotFound) {
            return;
        }

        if ($isFinished) {
            $this->endedLiveCards->add($stopwatchId);
        }
    }
}
