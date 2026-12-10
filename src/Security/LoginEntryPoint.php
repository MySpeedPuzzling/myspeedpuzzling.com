<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Sends an unauthenticated visitor to the login page, carrying where they were
 * headed in `?return=` - no session, no cookie.
 *
 * Replaces Auth0EntryPoint, which wrote a client-writable auth0_redirect_target
 * cookie that nothing was willing to honor (it was an open redirect, so
 * LoginFormAuthenticator deliberately ignored it), and pairs with
 * SessionFreeExceptionListener, which stops Symfony writing the same
 * destination into the session as _security.main.target_path.
 *
 * Why it matters beyond tidiness: a protected URL is reachable by anyone,
 * crawlers included, and there are 332 IsGranted/denyAccessUnlessGranted sites.
 * Every anonymous hit on one used to mint a persistent session row purely to
 * remember a destination the visitor will never come back for. See
 * docs/features/return-url.md.
 *
 * In the apps a page visit goes to the "Sign in to continue" page instead
 * (NativeSignInRequiredController): /login is a modal route of the path
 * configuration, and Hotwire Android showed a page reached by a redirect into
 * a modal context as an empty sheet. A frame, Live Component or XHR request
 * keeps the plain redirect - none of them is a page the shell routes. So does
 * a visitor who is signed in but not enough (a remember-me token where a fresh
 * sign-in is asked): the page sends a signed-in player on to `return`, which
 * would bring them straight back.
 */
final readonly class LoginEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function start(Request $request, null|AuthenticationException $authException = null): Response
    {
        if ($this->isNativeAppPageVisit($request)) {
            $locale = in_array($request->getLocale(), NativeTabController::LOCALES, true) ? $request->getLocale() : 'en';

            return new RedirectResponse(
                $this->urlGenerator->generate('native_sign_in_required', ['_locale' => $locale, ...$this->returnParameter($request)]),
            );
        }

        return new RedirectResponse(
            $this->urlGenerator->generate('login', $this->returnParameter($request)),
        );
    }

    private function isNativeAppPageVisit(Request $request): bool
    {
        return $this->tokenStorage->getToken() === null
            && PlatformDetector::fromRequest($request)->isNativeApp()
            && $request->isMethod('GET')
            && !$request->isXmlHttpRequest()
            && !$request->headers->has('Turbo-Frame')
            && !str_contains((string) $request->headers->get('Accept', ''), 'application/vnd.live-component');
    }

    /**
     * @return array<string, string>
     */
    private function returnParameter(Request $request): array
    {
        // Same conditions Symfony's own setTargetPath() applies: replaying a
        // non-safe method or an XHR after login would be wrong, not helpful.
        if (!$request->isMethodSafe() || $request->isXmlHttpRequest()) {
            return [];
        }

        // getRequestUri() is path + query, built by us from the actual request,
        // so it is same-origin by construction. Validated anyway - it is about
        // to become a redirect target, and this is the one place where being
        // wrong hands an attacker a post-login redirect.
        $returnUrl = ReturnUrl::tryFrom($request->getRequestUri());

        if ($returnUrl === null) {
            return [];
        }

        // Pointing back at the login page itself would loop
        if (str_contains($returnUrl->path, '/login')) {
            return [];
        }

        return ['return' => $returnUrl->path];
    }
}
