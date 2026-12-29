<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Controller\UndoEmailChangeController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\TwoFactor\SocialSignInCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorPending;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The second factor (docs/features/auth-hardening/two-factor.md):
 *
 *  - an account that has it gives a code once per device every 30 days before any page opens - after a password, an
 *    e-mailed code or a link. Signed in through Google, Microsoft, Apple or Facebook they are not asked: those have their
 *    own second factor. An admin always is, whichever way they signed in.
 *  - an admin without it sets it up before anything under /admin opens. By path, so a new admin page is covered without
 *    doing anything. Community moderators, who reach the review queues there, are not asked.
 *
 * API tokens and the widget's token have firewalls of their own and are not asked.
 */
final readonly class TwoFactorSubscriber implements EventSubscriberInterface
{
    public const string SETTINGS_ROUTE = 'settings_two_factor';
    public const string CHALLENGE_ROUTE = 'two_factor_challenge';

    /**
     * Open without the code: the code itself, the way out, and how to reach us with a lost phone
     */
    private const array OPEN_ROUTES = [
        self::CHALLENGE_ROUTE,
        'logout',
        'contact',
        'faq',
        'privacy_policy',
        'terms_of_service',
        // Whoever took the account over may have turned it on
        UndoEmailChangeController::ROUTE,
        'native_path_configuration',
    ];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private TwoFactorPending $twoFactorPending,
        private SocialSignInCookie $socialSignInCookie,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // Right after the firewall (8), which turned everybody without the role away
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (
            $event->isMainRequest() === false
            || $this->twoFactorPending->enabled === false
            || $request->attributes->getBoolean('_stateless')
            || $this->twoFactorPending->mayBeSignedIn($request) === false
        ) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$user instanceof UserAccount) {
            return;
        }

        $twoFactor = $this->twoFactorPending->twoFactorOf($user);

        if ($twoFactor === null) {
            if (self::isAdminPath($request) && $this->retrieveLoggedUserProfile->getProfile()?->isAdmin === true) {
                $this->redirect($event, self::SETTINGS_ROUTE);
            }

            return;
        }

        if ($this->twoFactorPending->gaveTheCode($twoFactor, $request)) {
            return;
        }

        // Asked before the visitor becomes a guest; a profile that cannot be read is no reason to let anybody in
        if (
            $this->socialSignInCookie->isValid($twoFactor, $user, $request)
            && $this->retrieveLoggedUserProfile->getProfile()?->isAdmin === false
        ) {
            return;
        }

        $this->twoFactorPending->askForTheCode($request);

        if (in_array($this->canonicalRoute($request), self::OPEN_ROUTES, true)) {
            return;
        }

        // A poll or a fetch has nobody to type a code
        if (TwoFactorPending::wantsHtml($request) === false) {
            $event->setResponse(new Response(status: Response::HTTP_FORBIDDEN, headers: ['Cache-Control' => 'no-store, private']));

            return;
        }

        $this->redirect($event, self::CHALLENGE_ROUTE);
    }

    private function redirect(RequestEvent $event, string $route): void
    {
        $return = $this->whereTo($event->getRequest());
        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate($route, $return === null ? [] : ['return' => $return]),
            Response::HTTP_SEE_OTHER,
            ['Cache-Control' => 'no-store, private'],
        ));
    }

    private function canonicalRoute(Request $request): string
    {
        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        return is_string($route) ? $route : '';
    }

    private static function isAdminPath(Request $request): bool
    {
        return preg_match('#^/admin(/|$)#', rawurldecode($request->getPathInfo())) === 1;
    }

    /**
     * A form cannot be sent again after the code: back to the page it was on
     */
    private function whereTo(Request $request): null|string
    {
        if ($request->isMethodSafe() && $request->headers->has('Turbo-Frame') === false) {
            return ReturnUrl::tryFrom($request->getRequestUri())?->path;
        }

        $referer = (string) $request->headers->get('Referer');
        $origin = $request->getSchemeAndHttpHost() . '/';

        return str_starts_with($referer, $origin)
            ? ReturnUrl::tryFrom(substr($referer, strlen($origin) - 1))?->path
            : null;
    }
}
