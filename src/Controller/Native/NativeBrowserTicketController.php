<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeBrowserTicketStore;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' system-browser hand-off (docs/features/mobile-apps/native-chrome.md WP13, V1-PLAN §7 #7): downloads, print
 * sheets and Turbo-less pages open in the system browser (path property `open_externally`). That browser has no
 * session, so for a signed-in player the shell first asks for a one-time ticket - with the WebView's cookies - and opens
 * the ticket's URL instead:
 *
 *  1. `POST /native/browser-ticket` {url} (app user agent + `X-MSP-Native: 1`, which no cross-site form can send): only
 *     for a URL whose route opens externally; answers {url} - `/native/browser/t/<ticket>` for a signed-in player
 *     (single use, 60 seconds, bound to that URL - NativeBrowserTicketStore), the URL itself for a guest;
 *  2. `GET /native/browser/t/{ticket}` in the browser (firewall `native_browser`: no session, nothing remembered):
 *     answers the URL's page or file for the ticket's player, as a sub-request of this one request. The browser is
 *     never signed in. A used or expired ticket gets a short page saying to open it from the app again.
 *
 * `GET /native/browser/open?to=<path>` sends the system browser to a page of this site, signed in there or not - the
 * live entry page's "Open in browser for offline use" (E-native-feel S8): the referee signs in in the browser once.
 */
final class NativeBrowserTicketController extends AbstractController
{
    public const string HEADER = 'X-MSP-Native';

    public function __construct(
        readonly private NativeBrowserTicketStore $tickets,
        readonly private RouterInterface $router,
        readonly private TokenStorageInterface $tokenStorage,
        readonly private UserAccountProvider $userProvider,
        readonly private HttpKernelInterface $httpKernel,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/native/browser-ticket', name: 'native_browser_ticket', methods: ['POST'])]
    public function issue(Request $request): JsonResponse
    {
        if (PlatformDetector::fromRequest($request)->isNativeApp() === false || $request->headers->get(self::HEADER) !== '1') {
            throw $this->createNotFoundException();
        }

        $payload = json_decode(substr($request->getContent(), 0, 4096), associative: true);
        $url = is_array($payload) && is_string($payload['url'] ?? null) ? $payload['url'] : '';
        $target = $this->externalTarget($url, $request);

        if ($target === null) {
            return $this->noStore(new JsonResponse(['url' => null], Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $user = $this->getUser();

        if ($user === null) {
            return $this->noStore(new JsonResponse(['url' => $target]));
        }

        $ticket = $this->tickets->issue($user->getUserIdentifier(), $target);

        return $this->noStore(new JsonResponse(['url' => $this->generateUrl('native_browser_ticket_open', ['ticket' => $ticket])]));
    }

    #[Route(path: '/native/browser/t/{ticket}', name: 'native_browser_ticket_open', requirements: ['ticket' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function open(Request $request, string $ticket): Response
    {
        $redeemed = $this->tickets->redeem($ticket);

        try {
            $user = $redeemed !== null ? $this->userProvider->loadUserByIdentifier($redeemed->userIdentifier) : null;
        } catch (UserNotFoundException) {
            $user = null;
        }

        if ($redeemed === null || $user === null) {
            return $this->noStore(new Response($this->renderView('native/browser_ticket_used.html.twig'), Response::HTTP_GONE));
        }

        parse_str((string) parse_url($redeemed->path, PHP_URL_QUERY), $query);

        $subRequest = $request->duplicate($query, [], [], null, [], array_merge($request->server->all(), [
            'REQUEST_URI' => $redeemed->path,
            'QUERY_STRING' => (string) parse_url($redeemed->path, PHP_URL_QUERY),
        ]));

        // This one request acts as the ticket's player; nothing is stored (stateless firewall), and the token goes
        // away with the request
        $this->tokenStorage->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        // It remembers the profile of the request - nobody's so far
        $this->retrieveLoggedUserProfile->reset();

        try {
            $response = $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST);
        } finally {
            $this->tokenStorage->setToken(null);
            $this->retrieveLoggedUserProfile->reset();
        }

        return $this->noStore($response);
    }

    #[Route(path: '/native/browser/open', name: 'native_browser_open', methods: ['GET'])]
    public function openInBrowser(Request $request): RedirectResponse
    {
        $to = ReturnUrl::tryFrom($request->query->getString('to'));

        return $this->noStore(new RedirectResponse($to !== null ? (string) $to : $this->generateUrl('homepage')));
    }

    /**
     * The path + query of `$url` when it is on this site and its route opens outside the app, else null.
     */
    private function externalTarget(string $url, Request $request): null|string
    {
        $parts = parse_url($url);

        if ($parts === false || (isset($parts['host']) && $parts['host'] !== $request->getHost())) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        // Matched as the browser will ask for it - a GET (this request is a POST, and the listed routes answer GET)
        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');

        try {
            $match = $this->router->match(rawurldecode($path));
        } catch (RoutingException) {
            return null;
        } finally {
            $context->setMethod($method);
        }

        $route = $match['_canonical_route'] ?? $match['_route'] ?? null;
        $query = $parts['query'] ?? '';
        $downloadQuery = is_string($route) ? (NativePathConfiguration::DOWNLOAD_QUERIES[$route] ?? null) : null;

        $opensExternally = in_array($route, [...NativePathConfiguration::EXTERNAL_ROUTES, ...NativePathConfiguration::DOWNLOAD_ROUTES], true)
            || ($downloadQuery !== null && in_array($downloadQuery, explode('&', $query), true));

        if (!$opensExternally) {
            return null;
        }

        return $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * @template T of Response
     * @param T $response
     * @return T
     */
    private function noStore(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
