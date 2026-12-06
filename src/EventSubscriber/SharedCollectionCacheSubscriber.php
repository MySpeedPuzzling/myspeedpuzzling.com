<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A response that showed a collection "Only people I choose" to a chosen viewer must never reach a shared cache,
 * whatever any other listener decided (docs/features/collections/home-collection/sharing.md). Such a viewer is always
 * signed in, so this is a second lock - the PrivateProfileRevealedCacheSubscriber pattern.
 */
readonly final class SharedCollectionCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CollectionAccess $collectionAccess,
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
        if ($this->collectionAccess->hasShownSharedCollection() === false) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
        $response->headers->set('Cache-Control', 'private, no-store');
    }
}
