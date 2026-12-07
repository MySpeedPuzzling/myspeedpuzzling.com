<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * An answer carrying a player's own copy photos - presigned URLs good for 15 minutes - never reaches a shared cache or
 * the browser's back-forward store, whatever page included the section (the "Your copy" sheet, its stream answers,
 * the section's own page): `Cache-Control: private, no-store` (docs/features/collections/home-collection/README.md).
 */
readonly final class CopyPhotoUrlsCacheSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CopyPhotoUrls $copyPhotoUrls,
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
        if ($this->copyPhotoUrls->hasMinted() === false) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);
        $response->headers->set('Cache-Control', 'private, no-store');
    }
}
