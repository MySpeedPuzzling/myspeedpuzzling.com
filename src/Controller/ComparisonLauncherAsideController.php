<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ComparisonLineUp;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Remembers "put aside" of the comparison launcher (docs/features/player-comparison.md D2 "Compact + aside") in a cookie
 * set by the server. comparison_launcher_controller.js writes the cookie itself first (the next page is right at once,
 * also offline) and then asks here: Safari's tracking prevention - in WKWebView too, so the iOS app - caps a cookie
 * written by a script at 7 days, one set by the server keeps its year.
 *
 * A UI preference of this browser, no state on the server - so no CSRF token (the launcher sits on cached, shared
 * pages). POST, as it changes something; signed in only (the launcher is for signed-in players; the session cookie is
 * SameSite=Lax, so a cross-site POST arrives signed out), and a request the browser marks cross-site is refused anyway.
 * Not HttpOnly: the script overwrites the same cookie.
 */
final class ComparisonLauncherAsideController
{
    public const int LIFETIME_DAYS = 365;

    public function __construct(
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(path: '/compare/launcher-aside', name: 'comparison_launcher_aside', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        if ($request->headers->get('Sec-Fetch-Site') === 'cross-site') {
            return new Response(null, Response::HTTP_FORBIDDEN);
        }

        $response = new Response(null, Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');

        if ($request->request->getString('aside') === '1') {
            $response->headers->setCookie(Cookie::create(ComparisonLineUp::LAUNCHER_ASIDE_COOKIE)
                ->withValue('1')
                ->withExpires($this->clock->now()->modify('+' . self::LIFETIME_DAYS . ' days'))
                ->withPath('/')
                ->withSecure($request->isSecure())
                ->withHttpOnly(false)
                ->withSameSite(Cookie::SAMESITE_LAX));

            return $response;
        }

        $response->headers->clearCookie(
            ComparisonLineUp::LAUNCHER_ASIDE_COOKIE,
            '/',
            null,
            $request->isSecure(),
            false,
            Cookie::SAMESITE_LAX,
        );

        return $response;
    }
}
