<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\PageAnchor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\UX\Turbo\TurboBundle;

/**
 * A form that leads to a place on a page (`redirectToRoute('my_profile', ['_fragment' => 'hidden-results'])`): Turbo follows
 * the redirect with fetch(), whose answer has lost the `#hidden-results`, and shows the page from its top. So the page that
 * the redirect ends at names the place in a header, and assets/anchor_after_form.js goes there.
 *
 * Only the request that follows the redirect gets it: Turbo sends the form's own `Accept` with it, through any number of
 * redirects, and with no visit or link. Never a frame, never an answer others may get, and no session is started for it.
 */
final readonly class AnchorAfterFormSubscriber implements EventSubscriberInterface
{
    public const string HEADER = 'X-Page-Anchor';

    private const string SESSION_KEY = 'anchor_after_form';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // Once everybody has decided about the answer and its caching, before the session is written (AbstractSessionListener, -1000)
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -950],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$this->isOfAForm($request) || !$this->hasSession($request)) {
            return;
        }

        $response = $event->getResponse();
        $followed = $this->takeFor($request);

        $location = $response->headers->get('Location');

        if ($response->isRedirection() && $location !== null) {
            $next = PageAnchor::ofRedirect($request, $location, $followed?->anchor, $this->clock->now());

            if ($next !== null) {
                $request->getSession()->set(self::SESSION_KEY, $next);
            }

            return;
        }

        if ($followed !== null && $this->isAPageOfTheirOwn($response)) {
            $response->headers->set(self::HEADER, rawurlencode($followed->anchor));
        }
    }

    private function isOfAForm(Request $request): bool
    {
        return str_contains((string) $request->headers->get('Accept'), TurboBundle::STREAM_MEDIA_TYPE)
            && !$request->headers->has('Turbo-Frame');
    }

    private function hasSession(Request $request): bool
    {
        return $request->hasSession() && ($request->hasPreviousSession() || $request->getSession()->isStarted());
    }

    private function takeFor(Request $request): null|PageAnchor
    {
        $session = $request->getSession();
        $kept = $session->get(self::SESSION_KEY);

        if ($kept === null) {
            return null;
        }

        $isFollowed = $request->isMethodSafe() && $kept instanceof PageAnchor && $kept->isFor($request, $this->clock->now());

        // A new form: whatever the one before led to is over
        if ($isFollowed || !$request->isMethodSafe()) {
            $session->remove(self::SESSION_KEY);
        }

        return $isFollowed ? $kept : null;
    }

    private function isAPageOfTheirOwn(Response $response): bool
    {
        // A page has no type of its own yet, Response::prepare() writes it
        $type = (string) $response->headers->get('Content-Type');

        return $response->isSuccessful()
            && ($type === '' || str_starts_with($type, 'text/html'))
            && !$response->headers->hasCacheControlDirective('public')
            && !$response->headers->hasCacheControlDirective('s-maxage');
    }
}
