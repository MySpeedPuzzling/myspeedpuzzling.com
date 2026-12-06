<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The e-mailed sign-in link signs in only by a POST to /login-link/check, sent by our own page
 * (SignInLinkCheckController) - which asks first when the visitor is signed in to another account. That POST carries no
 * CSRF token by design (the signed hash is the proof), so another site could post a valid link of its own straight to
 * it and skip the question: the session cookie is SameSite=Lax, a cross-site POST arrives without it, and the browser
 * would come back signed in to the sender's account (login CSRF).
 *
 * A cross-site POST is therefore not signed in: it is sent back (303) to the link's own page as a GET - a top-level
 * navigation that carries the visitor's cookies - where the usual rules apply (the question for a signed-in visitor, in
 * the apps unless this WebView asked for the link; otherwise one tap or the page's own submit, now same-origin).
 *
 * Cross-site = `Sec-Fetch-Site` present and neither `same-origin` nor `none`; without it (older browsers) an `Origin`
 * present and not this site's own (`null` - an opaque origin - is let through: it cannot be told apart from a
 * no-referrer page of our own in those browsers). No header at all = an old browser or a non-browser client: let
 * through, as before. Runs before the firewall (8), whose login_link authenticator answers the POST itself.
 */
final readonly class SignInLinkCrossSiteGuard implements EventSubscriberInterface
{
    private const string ROUTE = 'sign_in_link_check';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // After RouterListener (32) sets _route, before the firewall (8)
            KernelEvents::REQUEST => ['onKernelRequest', 12],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isMethodSafe() || $request->attributes->get('_route') !== self::ROUTE) {
            return;
        }

        if (!self::isCrossSite($request)) {
            return;
        }

        $this->logger->info('Cross-site sign-in link POST sent back to the link page', [
            'sec_fetch_site' => $request->headers->get('Sec-Fetch-Site'),
            'origin_host' => parse_url((string) $request->headers->get('Origin'), PHP_URL_HOST),
        ]);

        $user = $request->request->get('user');
        $expires = $request->request->get('expires');
        $hash = $request->request->get('hash');

        $target = is_string($user) && $user !== '' && is_string($expires) && $expires !== '' && is_string($hash) && $hash !== ''
            ? $this->urlGenerator->generate(self::ROUTE, ['user' => $user, 'expires' => $expires, 'hash' => $hash])
            : $this->urlGenerator->generate('sign_in_link_request');

        $event->setResponse(new RedirectResponse($target, Response::HTTP_SEE_OTHER));
    }

    public static function isCrossSite(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if ($fetchSite !== null) {
            return !in_array(strtolower($fetchSite), ['same-origin', 'none'], true);
        }

        $origin = $request->headers->get('Origin');

        if ($origin === null || $origin === '' || $origin === 'null') {
            return false;
        }

        return rtrim(strtolower($origin), '/') !== strtolower($request->getSchemeAndHttpHost());
    }
}
