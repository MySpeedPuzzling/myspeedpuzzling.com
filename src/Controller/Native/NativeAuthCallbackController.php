<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\Native\NativeAuthCallbackPolicy;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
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
    public function __construct(
        #[Autowire(service: 'monolog.logger.native_auth')]
        private readonly LoggerInterface $nativeAuthLogger,
    ) {
    }

    #[Route(
        path: NativeAuthCallback::HTTPS_PATH,
        name: 'native_auth_callback',
        // The system browser may hold a web session: its negotiated locale must not overwrite that player's language
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        // Each load is a sign-in that did not reach the app (counted - never the token itself)
        $this->nativeAuthLogger->info('Native sign-in https callback page loaded.', [
            'event' => 'https_callback_page',
            'has_token' => preg_match('/^[a-f0-9]{64}$/', $request->query->getString('token')) === 1,
            'error' => SocialLoginFailureReason::tryFrom($request->query->getString('error'))?->value,
            'platform' => NativeAuthCallbackPolicy::systemBrowserPlatform($request)->value,
        ]);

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
