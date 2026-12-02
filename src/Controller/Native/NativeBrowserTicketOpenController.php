<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Services\Native\NativeBrowserTicketStore;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The apps' system-browser hand-off, step 2 (NativeBrowserTicketController): the browser opens
 * `/native/browser/t/{ticket}` on the stateless firewall `native_browser` - no session, nothing remembered. This one
 * request acts as the ticket's player for one sub-request of the ticket's URL; the browser is never signed in. Only a
 * real GET redeems (a HEAD - a link preview - would burn it). A used or expired ticket gets a short page in the
 * browser's language saying to open it from the app again.
 *
 * The listed routes protect themselves (#[IsGranted], their voters / own-player checks): a sub-request skips
 * `access_control`. The token goes away before the body is sent, so a listed route must not stream its answer.
 */
final class NativeBrowserTicketOpenController extends AbstractController
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    public function __construct(
        readonly private NativeBrowserTicketStore $tickets,
        readonly private TokenStorageInterface $tokenStorage,
        readonly private UserAccountProvider $userProvider,
        readonly private HttpKernelInterface $httpKernel,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/native/browser/t/{ticket}', name: 'native_browser_ticket_open', requirements: ['ticket' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function __invoke(Request $request, string $ticket): Response
    {
        if ($request->getRealMethod() !== 'GET') {
            return self::noStore(new Response(status: Response::HTTP_METHOD_NOT_ALLOWED, headers: ['Allow' => 'GET']));
        }

        $redeemed = $this->tickets->redeem($ticket);

        try {
            $user = $redeemed !== null ? $this->userProvider->loadUserByIdentifier($redeemed->userIdentifier) : null;
        } catch (UserNotFoundException) {
            $user = null;
        }

        if ($redeemed === null || $user === null) {
            return self::noStore(new Response($this->renderView('native/browser_ticket_used.html.twig', [
                'locale' => $request->getPreferredLanguage(self::LOCALES) ?? 'en',
            ]), Response::HTTP_GONE));
        }

        parse_str((string) parse_url($redeemed->path, PHP_URL_QUERY), $query);

        $subRequest = $request->duplicate($query, [], [], null, [], array_merge($request->server->all(), [
            'REQUEST_URI' => $redeemed->path,
            'QUERY_STRING' => (string) parse_url($redeemed->path, PHP_URL_QUERY),
        ]));

        $this->tokenStorage->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        // It remembers the profile of the request - nobody's so far
        $this->retrieveLoggedUserProfile->reset();

        try {
            $response = $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST);
        } finally {
            $this->tokenStorage->setToken(null);
            $this->retrieveLoggedUserProfile->reset();
        }

        return self::noStore($response);
    }

    private static function noStore(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
