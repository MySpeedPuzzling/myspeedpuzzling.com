<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The claimed https callback of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md, "Verified https
 * callback"): `https://<site>/native/auth/callback?token=…|error=…`. The app's sign-in sheet catches this URL before it
 * is loaded (iOS ASWebAuthenticationSession `.https`, Android Auth Tab), so normally no request ever reaches it.
 *
 * It is a page only for the case it is NOT caught (a browser without the association, the URL copied somewhere): it
 * says to go back to the app and try again. It never forwards anywhere (the custom scheme would hand the token to any
 * app that claims it), never echoes the token, sends no referrer, is never stored or indexed - and it is no 404, so a
 * stray visit is not an error page.
 */
final class NativeAuthCallbackController extends AbstractController
{
    #[Route(
        path: NativeAuthCallback::HTTPS_PATH,
        name: 'native_auth_callback',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $response = $this->render('native/auth_callback.html.twig');

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
