<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Query\GetArtistPages;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * An artist page whose slug belonged to an artist that was renamed or merged away (artist_slug_redirect) answers 301
 * to the same page of the artist it belongs to now (docs/features/artists/README.md) - like
 * ManufacturerSlugRedirectSubscriber for brands. Runs on the 404 only, so a page that exists never pays for the lookup.
 */
readonly final class ArtistSlugRedirectSubscriber implements EventSubscriberInterface
{
    private const array ARTIST_ROUTES = [
        'artist_detail',
        'artist_detail_page',
    ];

    public function __construct(
        private GetArtistPages $getArtistPages,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Before ErrorListener logs the 404 (priority 0)
        return [KernelEvents::EXCEPTION => ['onKernelException', 8]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest() === false || ($event->getThrowable() instanceof NotFoundHttpException) === false) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');
        $routeParams = $request->attributes->get('_route_params');

        if (
            in_array($route, self::ARTIST_ROUTES, true) === false
            || is_array($routeParams) === false
            || is_string($routeParams['slug'] ?? null) === false
        ) {
            return;
        }

        $targetSlug = $this->getArtistPages->redirectedSlug($routeParams['slug']);

        if ($targetSlug === null) {
            return;
        }

        $url = $this->urlGenerator->generate($route, ['slug' => $targetSlug] + $routeParams);
        $queryString = $request->getQueryString();

        $event->setResponse(new RedirectResponse(
            $queryString !== null ? $url . '?' . $queryString : $url,
            Response::HTTP_MOVED_PERMANENTLY,
        ));
    }
}
