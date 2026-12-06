<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\LoginLinkRequest;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Repository\LoginLinkRequestRepository;
use SpeedPuzzling\Web\Security\LoginLinkSuccessHandler;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SignInCodePending;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The target of every emailed sign-in link.
 *
 * Opening the link (GET) does not sign anybody in: it renders a form that
 * re-posts the link's `user`, `expires` and `hash` to this same path, and only
 * that POST is claimed by the login_link authenticator (`check_post_only`,
 * config/packages/security.php). The page submits itself with an inline
 * script, so a person still lands straight on their profile; a "Sign me in"
 * button covers browsers without JavaScript. Mail providers fetch the URLs they
 * deliver - Outlook's Safe Links does it at the moment of the click, from
 * Microsoft's own servers, with a bare HTTP client - and a GET that signed in
 * consumed the single-use link before the reader's browser ever arrived. A
 * fetch that only renders a form burns nothing.
 *
 * The authenticator answers the POST before routing hands over, so a POST only
 * reaches this action when the firewall is not in play at all (misconfiguration);
 * the safe move is then to send the visitor back for a fresh link rather than
 * to render a page that suggests they are signed in.
 *
 * Signed in to the link's own account already, the page redirects where the sign-in would have led - the page booked
 * with the link, else the profile (no second sign-in).
 *
 * The page does NOT submit itself (it shows a button and names the account) when
 * (docs/features/mobile-apps/links-and-quick-actions.md, "The e-mailed sign-in link"):
 * - the visitor is already signed in to ANOTHER account - web and apps: a link
 *   someone else sent must not silently swap the session (login CSRF);
 * - in the apps, the link was not asked for by this WebView: links open the app
 *   from outside (universal links / App Links), so a link sent by somebody else
 *   would otherwise sign the app in on its own. "Asked for here" = this session
 *   holds the pending sign-in code of the link's request (SignInCodePending).
 * The account is looked up by the link's hash in our own request rows, so nothing
 * is shown for a link we never issued. Another site cannot skip this page by posting
 * a link of its own: SignInLinkCrossSiteGuard sends a cross-site POST back here as a GET.
 */
final class SignInLinkCheckController extends AbstractController
{
    public function __construct(
        private readonly LoginLinkRequestRepository $loginLinkRequestRepository,
        private readonly SignInCodePending $signInCodePending,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/login-link/check',
        name: 'sign_in_link_check',
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        if (!$request->isMethodSafe()) {
            return $this->redirectToRoute('sign_in_link_request');
        }

        $user = $request->query->get('user');
        $expires = $request->query->get('expires');
        $hash = $request->query->get('hash');

        // Not signature-checked here on purpose: a tampered link fails in the
        // authenticator on submit, with the same message as an expired or used one
        if (!is_string($user) || $user === '' || !is_string($expires) || $expires === '' || !is_string($hash) || $hash === '') {
            return $this->redirectToRoute('sign_in_link_request');
        }

        $linkRequest = $this->loginLinkRequestRepository->findByHashedToken(LoginLinkRequest::hashToken($hash));
        $signedIn = $this->getUser();

        // Already signed in to the link's own account (the page reloaded under the "Set a fresh password?" sheet the
        // sign-in opened in the apps, Back in a browser, the link opened twice): no second sign-in - within the reuse
        // grace window it succeeded again and put the same sheet up again, a loop the apps could not close
        if ($linkRequest !== null && $signedIn instanceof UserAccount && $signedIn->userId === $linkRequest->userAccount->userId) {
            // On the web: where the sign-in would have led - the page booked with the link (validated again, as
            // LoginLinkSuccessHandler does), else the profile. In the apps always the profile: the booked page there is
            // /native/after-sign-in, whose refresh_historical_location made Hotwire iOS visit this link page again - a loop
            $returnUrl = PlatformDetector::fromRequest($request)->isNativeApp() ? null : LoginLinkSuccessHandler::linkReturnUrl($linkRequest->returnPath);

            return $returnUrl !== null ? $this->redirect($returnUrl->path) : $this->redirectToRoute('my_profile');
        }

        $confirm = $linkRequest === null ? null : $this->confirmation($request, $linkRequest);

        $response = $this->render('sign_in_link_check.html.twig', [
            'user' => $user,
            'expires' => $expires,
            'hash' => $hash,
            'confirm' => $confirm,
            // The iOS app submits through Turbo (no WebView navigation cutting into the visit that brought this page -
            // "No connection"); an Auth0-legacy account keeps the plain POST, whose "Set a fresh password?" sheet a
            // Turbo submit lost (links-and-quick-actions.md "Where the link lands in the apps")
            'turbo_submit' => PlatformDetector::fromRequest($request) === Platform::Ios
                && $linkRequest !== null
                && $linkRequest->userAccount->legacyAuth0 === false,
        ]);

        if ($confirm !== null) {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        }

        return $response;
    }

    /**
     * Null = submit at once (today's behaviour); otherwise what the page asks before signing in.
     *
     * @return null|array{kind: 'switch'|'app', target: string, current: null|string}
     */
    private function confirmation(Request $request, LoginLinkRequest $linkRequest): null|array
    {
        $target = NativeAuthPendingConfirmation::maskEmail($linkRequest->userAccount->email) ?? '';
        $signedIn = $this->getUser();

        if ($signedIn instanceof UserAccount && $signedIn->userId !== $linkRequest->userAccount->userId) {
            $profile = $this->retrieveLoggedUserProfile->getProfile();

            return [
                'kind' => 'switch',
                'target' => $target,
                'current' => $profile !== null ? PlayerDisplayName::of($profile->playerName, $profile->code) : NativeAuthPendingConfirmation::maskEmail($signedIn->email),
            ];
        }

        if ($signedIn !== null || PlatformDetector::fromRequest($request)->isNativeApp() === false) {
            return null;
        }

        $pending = $this->signInCodePending->get($request);

        if ($pending !== null && $pending['request_id']->equals($linkRequest->id)) {
            return null;
        }

        return ['kind' => 'app', 'target' => $target, 'current' => null];
    }
}
