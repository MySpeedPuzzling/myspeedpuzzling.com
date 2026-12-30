<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\Session\TakenMessages;
use SpeedPuzzling\Web\Value\TrackedParts;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turbo throws a page away and loads it once more when its sheets or scripts are not those of the page on the screen: from
 * a page that is only light to one that can be dark, to a page with a sheet of its own, after a release. A one-time message
 * was used up by the first answer, and nobody ever saw it. So when the two differ, the messages go back into the session
 * and Turbo is told at once to load the page, which then shows them.
 *
 * Only for an answer that used up a message; every other one stays as it is. The full load never brings the header, so it
 * cannot go round in circles. Why this way: docs/design-system/notices-and-messages.md.
 */
final readonly class PageLoadedAgainSubscriber implements EventSubscriberInterface
{
    public const string LOAD_AGAIN = '<!DOCTYPE html><html><head><meta name="turbo-visit-control" content="reload"></head><body></body></html>';

    public function __construct(
        private TakenMessages $taken,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // Once everybody has decided about the answer and its caching, before the session is written (AbstractSessionListener, -1000)
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -990],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        $onTheScreen = TrackedParts::said($request->headers->get(TrackedParts::HEADER));

        if (!$event->isMainRequest() || $onTheScreen === null || !$this->isAWholePage($request, $response) || !$request->hasSession(true)) {
            return;
        }

        $session = $request->getSession();

        if (!$session instanceof FlashBagAwareSessionInterface || !$session->isStarted() || !$this->taken->isSomethingGone($session->getFlashBag())) {
            return;
        }

        $ofThisPage = TrackedParts::ofPage((string) $response->getContent());

        if ($ofThisPage === null || $ofThisPage === $onTheScreen) {
            return;
        }

        $this->taken->putBack($session->getFlashBag());

        // The same answer with its cookies, only its page is gone
        $response->setContent(self::LOAD_AGAIN);
        $response->headers->remove('ETag');
        $response->headers->remove('Last-Modified');
        $response->headers->set('Cache-Control', 'no-store, private');
    }

    private function isAWholePage(Request $request, Response $response): bool
    {
        return $request->isMethod('GET')
            && !$request->headers->has('Turbo-Frame')
            && $response->getStatusCode() === Response::HTTP_OK
            && str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')
            && $response->getContent() !== false;
    }
}
