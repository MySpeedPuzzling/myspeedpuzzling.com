<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every answer of API v1 competition management (`/api/v1/competitions/{id}/manage/…`, docs/features/api/README.md
 * "Competition management") carries secret round puzzles for their organisers - `Cache-Control: private, no-store`
 * on all of them, the POST actions and the errors included (API Platform's cache headers only reach a successful GET).
 */
final readonly class ManagedCompetitionApiNoStoreSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() === false) {
            return;
        }

        if (preg_match('#^/api/v1/competitions/[^/]+/manage(/|$)#', $event->getRequest()->getPathInfo()) !== 1) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'private, no-store');
    }
}
