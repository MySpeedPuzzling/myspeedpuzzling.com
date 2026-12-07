<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A response that showed a gallery because of who the viewer is (chosen for it, on the private owner's allow list) must
 * never reach a shared cache, whatever any other listener decided (docs/features/galleries.md §3.1). Such a viewer is
 * always signed in, so this is a second lock - the SharedCollectionCacheSubscriber pattern.
 */
readonly final class SharedGalleryCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private GalleryAccess $galleryAccess,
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
        if ($this->galleryAccess->hasShownSharedGallery() === false) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
        $response->headers->set('Cache-Control', 'private, no-store');
    }
}
