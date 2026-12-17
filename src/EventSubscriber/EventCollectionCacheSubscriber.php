<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A response that showed an event's collection only some people may see (attendees, chosen people, an event that is not
 * public) must never reach a shared cache, whatever any other listener decided
 * (docs/features/collections/event-collections.md) - the SharedCollectionCacheSubscriber pattern.
 */
readonly final class EventCollectionCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EventCollectionAccess $eventCollectionAccess,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After AnonymousCacheHeadersSubscriber (-900), which is the one that makes responses public
        return [
            KernelEvents::RESPONSE => ['onResponse', -910],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($this->eventCollectionAccess->hasShownLimitedCollection() === false) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
        $response->headers->set('Cache-Control', 'private, no-store');
    }
}
