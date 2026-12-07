<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Where a magic sign-in link lands (UX funnel §5, issue #147): users who came
 * from Auth0 are offered a one-time, skippable "set a fresh password" prompt, so
 * their password manager finally stores the credential under myspeedpuzzling.com
 * instead of the old sign-in domain. Everybody else goes where they were headed
 * when they asked for the link (the login page's ?return=, booked with the link
 * by SingleUseLoginLinkHandler), or to the profile.
 *
 * The 6-digit code lands the same way (SignInCodeAuthenticator → afterSignInCode()), with one difference: the code is
 * typed in the apps' sign-in sheet, the link never runs there - it opens as a page of its own (a pushed page, or from
 * the mail app through a universal link / App Link). The apps book `/native/after-sign-in` with both, the place that
 * closes the sheet and reloads the tab under it (NativeHistoricalLocationController). After the link there is no sheet
 * to close: the refresh reloaded the screen whose own URL was that path - Android looped endlessly (docs/features/
 * mobile-apps/links-and-quick-actions.md, "Where the link lands in the apps"). So the link lands on the profile instead
 * of a native-only path; a normal booked page stays the target.
 *
 * In the Android app the link (without a booked page) lands at the Me tab's root instead (`/native/signed-in`,
 * `replace_root` in Android's path configuration): the link opens as a page pushed on the Me tab - on a guest, over the
 * sign-in gate - and the WebView's plain POST makes the profile one more pushed page, so the profile showed Back twice
 * (the link's page, then the gate). iOS submits the link through Turbo, which replaces the link's page itself, and keeps
 * the profile (its path configuration has no such rule: a `replace_root` there is the sign-out landing at Home).
 */
final readonly class LoginLinkSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The e-mailed link (login_link authenticator).
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        return $this->landing($request, $token, fromLink: true);
    }

    /**
     * The 6-digit code (SignInCodeAuthenticator) - in the apps typed into the sign-in sheet, so the booked
     * `/native/after-sign-in` is right: it closes the sheet.
     */
    public function afterSignInCode(Request $request, TokenInterface $token): Response
    {
        return $this->landing($request, $token, fromLink: false);
    }

    /**
     * The page booked with a link that the link itself may land on - null for none, or for a path that only means
     * something inside the apps' sign-in sheet (also SignInLinkCheckController, for a link opened again).
     */
    public static function linkReturnUrl(null|string $bookedPath): null|ReturnUrl
    {
        // Validated again on the way out: the booked value came from a form field
        $returnUrl = ReturnUrl::tryFrom($bookedPath);

        if ($returnUrl === null || NativeHistoricalLocationController::isNativeOnlyPath($returnUrl->path)) {
            return null;
        }

        return $returnUrl;
    }

    private function landing(Request $request, TokenInterface $token, bool $fromLink): Response
    {
        $user = $token->getUser();

        if ($user instanceof UserAccount && $user->legacyAuth0) {
            // Consumed by the prompt controller - the prompt is offered exactly once,
            // right after the link login, and never becomes a standing "set password
            // without knowing the old one" door
            $request->getSession()->set(SignInLinkPasswordPrompt::SESSION_KEY, true);

            return new RedirectResponse(
                $this->urlGenerator->generate('set_password_after_sign_in_link'),
            );
        }

        $returnPath = $request->attributes->get(SingleUseLoginLinkHandler::RETURN_PATH_ATTRIBUTE);
        $returnPath = is_string($returnPath) ? $returnPath : null;

        // Validated again on the way out: the booked value came from a form field
        $returnUrl = $fromLink ? self::linkReturnUrl($returnPath) : ReturnUrl::tryFrom($returnPath);

        if ($returnUrl !== null) {
            return new RedirectResponse($returnUrl->path);
        }

        if ($fromLink && PlatformDetector::fromRequest($request) === Platform::Android) {
            return new RedirectResponse(NativeTabController::SIGNED_IN);
        }

        return new RedirectResponse($this->urlGenerator->generate('my_profile'));
    }
}
