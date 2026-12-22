<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Security\LoginCheckRequired;
use SpeedPuzzling\Web\Security\LoginFormAuthenticator;
use SpeedPuzzling\Web\Security\LoginFormIncomplete;
use SpeedPuzzling\Web\Security\PasswordGuessGuard;
use SpeedPuzzling\Web\Services\Turnstile\TurnstileVerifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Renders the sign-in page. The POST it submits is handled by
 * LoginFormAuthenticator before routing ever reaches this controller, so this
 * action only ever renders the page.
 *
 * The page must not start a session: AuthenticationUtils only reads the session
 * when the visitor already has one, which keeps anonymous GETs session-free
 * (#164 constraint, README §Anonymous-cacheability).
 */
final class LoginController extends AbstractController
{
    public function __construct(
        private readonly PasswordGuessGuard $passwordGuessGuard,
        private readonly TurnstileVerifier $turnstile,
    ) {
    }

    public function __invoke(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        // Only a *fully* authenticated visitor is bounced away. A visitor holding
        // nothing but the 30-day remember-me cookie must be able to reach this
        // form, or any access_control/IsGranted rule that still asks for
        // IS_AUTHENTICATED_FULLY turns into an infinite redirect: the rule denies,
        // LoginEntryPoint sends them to /login, and /login sends them back to the
        // page that denied them. Rendering the form instead lets them upgrade the
        // remember-me token to a full one, which is the only way out of that loop.
        if ($this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('my_profile');
        }

        $error = $authenticationUtils->getLastAuthenticationError();

        $lastEmail = $authenticationUtils->getLastUsername();
        // After many wrong passwords (LoginFormAuthenticator refuses the next one without it). Null = no check
        $turnstileSiteKey = $this->turnstile->isOn() && $this->passwordGuessGuard->needsCheck($lastEmail, $request->getClientIp())
            ? $this->turnstile->siteKey()
            : null;

        return $this->render('login.html.twig', [
            'turnstile_site_key' => $turnstileSiteKey,
            'turnstile_action' => LoginFormAuthenticator::TURNSTILE_ACTION,
            // An empty field gets its own message under it (the form has novalidate)
            'email_missing' => $error instanceof LoginFormIncomplete && $error->emailMissing,
            'password_missing' => $error instanceof LoginFormIncomplete && $error->passwordMissing,
            'last_email' => $lastEmail,
            'error' => $error,
            // Wrong password and unknown address are both BadCredentials (the
            // authenticator hides which one), so 'credentials' never reveals
            // whether an account exists. Anything else - social sign-in failures,
            // an expired CSRF token - keeps its own translated message.
            'failure_kind' => match (true) {
                $error === null => null,
                $error instanceof LoginFormIncomplete => 'incomplete',
                $error instanceof TooManyLoginAttemptsAuthenticationException => 'throttled',
                $error instanceof LoginCheckRequired => 'check',
                $error instanceof BadCredentialsException => 'credentials',
                default => 'other',
            },
        ]);
    }
}
