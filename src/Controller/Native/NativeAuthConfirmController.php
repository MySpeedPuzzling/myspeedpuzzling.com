<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\Native\NativeAuthAppRedirect;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\Native\NativeAuthHandoffStore;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\SocialLoginFailureReason;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Our own confirmation page in the SYSTEM browser between the provider and the app (docs/features/mobile-apps/
 * social-sign-in.md, "Confirmation page"): "Sign in to the MySpeedPuzzling app as <name>?" with Continue and Cancel.
 *
 * - GET shows the page for the sign-in this browser holds (the `msp_native_confirm` cookie the callback set).
 * - POST Continue: only here the single-use hand-off token is minted (two minutes, bound to the WebView's verifier, as
 *   before) and the browser is sent to the app's callback with it (claimed https URL or custom scheme -
 *   NativeAuthCallback, as the shell asked at the start). POST Cancel leaves for the app with
 *   "provider_cancelled". Both need the cookie AND the form's nonce (a synchronizer token kept with the pending sign-in,
 *   independent of Origin / Referer), and both use the pending sign-in up - a second Continue mints nothing.
 * - Anything missing, expired or wrong ends in the app with "state_invalid" (took too long or was opened twice).
 *
 * The page is standalone (no app.js, no Turbo: a fetch-based form submission could not follow the redirect to the
 * custom scheme), never framed, never stored, never indexed.
 */
final class NativeAuthConfirmController extends AbstractController
{
    public const string CONTINUE = 'continue';

    public const string CANCEL = 'cancel';

    public function __construct(
        private readonly NativeAuthHandoffStore $handoffStore,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly NativeAuthAppRedirect $appRedirect,
    ) {
    }

    #[Route(
        path: '/native/auth/{provider}/confirm',
        name: 'native_auth_confirm',
        // The system browser may hold a web session: its negotiated locale must not overwrite that player's language
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $provider): Response
    {
        $oauthProvider = OauthProvider::tryFrom($provider);

        if ($oauthProvider === null) {
            throw new NotFoundHttpException();
        }

        $id = NativeAuthBinding::confirmationIdFrom($request);
        $pending = $this->handoffStore->peekConfirmation($id);

        if ($pending === null || $pending->provider !== $oauthProvider || $pending->expiresAt <= $this->clock->now()) {
            // Nothing to read the callback mode from: the URL carries it (an error has no token to lose)
            $callback = NativeAuthCallback::fromQueryValue($request->query->get('callback'));

            return $this->toApp($request, $callback, ['error' => SocialLoginFailureReason::StateInvalid->value, 'provider' => $oauthProvider->value]);
        }

        // The pending sign-in is authoritative - never the URL - for where a token goes
        $callback = $pending->callback ?? NativeAuthCallback::Scheme;

        if ($request->isMethod('POST') === false) {
            return $this->page($pending);
        }

        // Single-use whatever the answer: a wrong nonce, a cancel and a Continue all end this pending sign-in
        $consumed = $this->handoffStore->consumeConfirmation($id);
        $nonce = $request->request->getString('_nonce');

        if ($consumed === false || $nonce === '' || hash_equals($pending->csrfNonce, $nonce) === false) {
            $this->logger->info('Native social sign-in confirmation refused: used already, or the form nonce does not match.', [
                'provider' => $oauthProvider->value,
            ]);

            return $this->toApp($request, $callback, ['error' => SocialLoginFailureReason::StateInvalid->value, 'provider' => $oauthProvider->value]);
        }

        if ($request->request->getString('action') !== self::CONTINUE) {
            return $this->toApp($request, $callback, ['error' => SocialLoginFailureReason::ProviderCancelled->value, 'provider' => $oauthProvider->value]);
        }

        $token = $this->handoffStore->issue($pending->toHandoff(
            $this->clock->now()->modify('+' . NativeAuthHandoffStore::TTL_SECONDS . ' seconds'),
        ));

        return $this->toApp($request, $callback, ['token' => $token]);
    }

    private function page(NativeAuthPendingConfirmation $pending): Response
    {
        $response = $this->render('native/confirm_sign_in.html.twig', [
            'pending' => $pending,
            'provider_label' => $pending->provider->displayName(),
            'continue_action' => self::CONTINUE,
            'cancel_action' => self::CANCEL,
            'callback' => ($pending->callback ?? NativeAuthCallback::Scheme)->value,
        ]);

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        // Never in a frame: a click on Continue must be the player's own, on our page in the sign-in sheet
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * @param array<string, string> $query
     */
    private function toApp(Request $request, NativeAuthCallback $callback, array $query): Response
    {
        $response = $this->appRedirect->to($callback, $query);
        NativeAuthBinding::clearConfirmationCookie($request, $response);

        return $response;
    }
}
