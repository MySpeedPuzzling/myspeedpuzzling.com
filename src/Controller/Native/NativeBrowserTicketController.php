<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeBrowserTargets;
use SpeedPuzzling\Web\Services\Native\NativeBrowserTicketStore;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' system-browser hand-off, step 1 (docs/features/mobile-apps/native-chrome.md WP13, V1-PLAN §7 #7): downloads,
 * print sheets and Turbo-less pages open in the system browser (path property `open_externally`). That browser has no
 * session, so the shell first posts the URL here - with the WebView's cookies, the app user agent and
 * `X-MSP-Native: 1` (no cross-site form can send that header) - and opens what it gets back:
 *
 *  - `/native/browser/t/<ticket>` for a signed-in player and a page that needs the session (NativeBrowserTicketStore:
 *    single use, 60 seconds, bound to that URL; redeemed by NativeBrowserTicketOpenController);
 *  - the URL itself for a guest or a public page (NativeBrowserTargets::SESSIONLESS_ROUTES), so its address stays usable.
 *
 * Locale-free route: it keeps the player's language (UserLocaleListener::KEEPS_PLAYER_LOCALE).
 */
final class NativeBrowserTicketController extends AbstractController
{
    public const string HEADER = 'X-MSP-Native';

    public function __construct(
        readonly private NativeBrowserTicketStore $tickets,
        readonly private NativeBrowserTargets $targets,
        readonly private RateLimiterFactoryInterface $nativeBrowserTicketLimiter,
    ) {
    }

    #[Route(
        path: '/native/browser-ticket',
        name: 'native_browser_ticket',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        if (PlatformDetector::fromRequest($request)->isNativeApp() === false || $request->headers->get(self::HEADER) !== '1') {
            throw $this->createNotFoundException();
        }

        $payload = json_decode(substr($request->getContent(), 0, 4096), associative: true);
        $url = is_array($payload) && is_string($payload['url'] ?? null) ? $payload['url'] : '';
        $target = $this->targets->target($url, $request->getHost());

        if ($target === null) {
            return self::noStore(new JsonResponse(['url' => null], Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $user = $this->getUser();

        if ($user === null || $target->needsSession === false) {
            return self::noStore(new JsonResponse(['url' => $target->pathAndQuery]));
        }

        if ($this->nativeBrowserTicketLimiter->create($user->getUserIdentifier())->consume()->isAccepted() === false) {
            return self::noStore(new JsonResponse(['url' => null], Response::HTTP_TOO_MANY_REQUESTS));
        }

        $ticket = $this->tickets->issue($user->getUserIdentifier(), $target->pathAndQuery);

        return self::noStore(new JsonResponse(['url' => $this->generateUrl('native_browser_ticket_open', ['ticket' => $ticket])]));
    }

    private static function noStore(JsonResponse $response): JsonResponse
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
