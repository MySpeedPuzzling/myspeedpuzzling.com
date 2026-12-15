<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\Native\NativeLanguage;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * An app speaks one language: a page asked for in another one than the chosen (NativeLanguage) is answered by a redirect
 * to the same page in the chosen one. Each tab has a WebView and a stack of its own, so after a language switch their
 * pages, links and pull-to-refresh still ask for the old language's URLs
 * (docs/features/mobile-apps/native-chrome.md "Choosing the language"). Whole pages only - never a frame, a Live
 * Component or a script's request, whose answer belongs into the page already there. The web is left alone: there the
 * URL is the language.
 */
final readonly class NativeLanguageRedirectSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // After the firewall (8): the player is known
        return [KernelEvents::REQUEST => ['onKernelRequest', 1]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (
            !$event->isMainRequest()
            || !$request->isMethod('GET')
            || $request->headers->has('Turbo-Frame')
            || !str_contains((string) $request->headers->get('Accept'), 'text/html')
            || !PlatformDetector::fromRequest($request)->isNativeApp()
        ) {
            return;
        }

        $route = $request->attributes->get('_route');
        $parameters = $request->attributes->get('_route_params');

        if (!is_string($route) || !is_array($parameters) || !is_string($parameters['_locale'] ?? null)) {
            return;
        }

        $chosen = NativeLanguage::chosen($this->retrieveLoggedUserProfile->getProfile(), $request);

        if ($chosen === null || $chosen === $parameters['_locale']) {
            return;
        }

        try {
            $url = $this->urlGenerator->generate($route, [...$request->query->all(), ...$parameters, '_locale' => $chosen]);
        } catch (RoutingException) {
            // Not a page of that language: shown as asked for
            return;
        }

        // A route with a fixed language and no version in the other one only gains `?_locale=`: never a redirect to itself
        if (parse_url($url, PHP_URL_PATH) === $request->getBaseUrl() . $request->getPathInfo()) {
            return;
        }

        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $event->setResponse($response);
    }
}
