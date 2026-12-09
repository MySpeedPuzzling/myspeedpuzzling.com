<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\HomeFeed\FeedStatsCounter;
use SpeedPuzzling\Web\Services\HomeFeed\FeedStatsRecorder;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Writes a request's feed counters after the response is sent (feed_daily_stats, docs/features/home-feed/ranking.md):
 * what the feed's pages recorded (FeedStatsRecorder), plus the actions known from the route - "↑ N new" tapped, "Show
 * fewer", "Hide player". One Redis round-trip; never a database write on the request.
 */
final readonly class FeedStatsSubscriber implements EventSubscriberInterface
{
    private const array ACTIONS = [
        'hub_feed_new_items' => 'new_pill_tap',
        'hub_feed_show_fewer' => 'show_fewer',
        'hub_feed_hide_player' => 'hide_player',
    ];

    public function __construct(
        private FeedStatsRecorder $recorder,
        private FeedStatsCounter $counter,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        try {
            $request = $event->getRequest();
            $route = $request->attributes->get('_route');

            if (is_string($route) && isset(self::ACTIONS[$route]) && $event->getResponse()->getStatusCode() < 400) {
                $chip = $route === 'hub_feed_new_items' ? FeedChip::fromQuery($request->query->get('chip'))->value : FeedStatsRecorder::ANY_CHIP;
                $this->recorder->count($chip, self::ACTIONS[$route]);
            }

            $pending = $this->recorder->pending();

            if ($pending !== []) {
                $this->counter->add($this->clock->now(), $pending);
            }
        } catch (\Throwable $e) {
            // Statistics never break a request (nor, in worker mode, the worker)
            $this->logger->warning('Recording feed statistics failed', ['exception' => $e]);
        } finally {
            $this->recorder->reset();
        }
    }
}
