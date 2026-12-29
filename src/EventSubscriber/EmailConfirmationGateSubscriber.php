<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Controller\ConfirmEmailController;
use SpeedPuzzling\Web\Controller\CorrectEmailAddressController;
use SpeedPuzzling\Web\Controller\UndoEmailChangeController;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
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
 * The first e-mail to a new account came back because the address is wrong (docs/features/email-confirmation.md): opening a
 * page leads to the one that says why and takes another address.
 *
 * Only opening a page. What an open page does - saving a result, a frame, a poll - goes through, so nothing typed is ever
 * lost; and the pages of online events are left alone, where a clock is running. Accounts from before the rule and accounts
 * that confirmed an address once never get here (UserAccount::$emailConfirmationDue), so for them it costs no query.
 */
final readonly class EmailConfirmationGateSubscriber implements EventSubscriberInterface
{
    /**
     * The correction itself, the way out, how to reach us, and leaving for good
     */
    private const array OPEN_ROUTES = [
        CorrectEmailAddressController::ROUTE,
        ConfirmEmailController::ROUTE,
        'verify_email',
        'logout',
        'contact',
        'faq',
        'privacy_policy',
        'terms_of_service',
        'settings_delete_account',
        'request_account_deletion',
        'confirm_account_deletion',
        'account_deleted',
        'data_deletion',
        UndoEmailChangeController::ROUTE,
        TwoFactorSubscriber::CHALLENGE_ROUTE,
        'native_path_configuration',
    ];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private TwoFactorPending $twoFactorPending,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private OnlineEventPages $onlineEventPages,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // Right after the second factor (7): until its code is given the visitor is a guest
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 6],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (
            $event->isMainRequest() === false
            || $request->attributes->getBoolean('_stateless')
            || TwoFactorPending::opensPage($request) === false
            // Asking the token storage would start a session for every guest
            || $this->twoFactorPending->mayBeSignedIn($request) === false
        ) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$user instanceof UserAccount || $user->emailConfirmationDue === false || $this->staysOpen($request)) {
            return;
        }

        if ($this->retrieveLoggedUserProfile->getProfile()?->emailConfirmation?->mustCorrectTheAddress() !== true) {
            return;
        }

        $return = ReturnUrl::tryFrom($request->getRequestUri())?->path;
        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate(CorrectEmailAddressController::ROUTE, $return === null ? [] : ['return' => $return]),
            Response::HTTP_SEE_OTHER,
            ['Cache-Control' => 'no-store, private'],
        ));
    }

    private function staysOpen(Request $request): bool
    {
        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        // No route: a 404 says so by itself
        return is_string($route) === false
            || in_array($route, self::OPEN_ROUTES, true)
            || $this->onlineEventPages->includes($route);
    }
}
