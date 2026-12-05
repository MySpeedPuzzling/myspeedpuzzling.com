<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Query\GetRememberMeGeneration;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * The one way back in that the sign-out generation (RevokeRememberMeOnSignOutSubscriber) cannot close by itself: a
 * request that signed in from the remember-me cookie just BEFORE the sign-out bumped the generation. Its cookie checked
 * out, it made a new session for it - and its answer, arriving after the sign-out's, would hand the device that new
 * session. So before such an answer leaves, the generation is read again: changed means the player signed out while
 * this request ran, and the request ends signed out too - token dropped, its new session destroyed, the cookie deleted.
 *
 * Only requests that signed in from the cookie pay the one primary-key read; ordinary signed-in requests ride on their
 * session, which the sign-out destroyed (PostgresSessionHandler does not write a destroyed session back).
 *
 * Kernel.response priority 5: above the firewall's ContextListener and RememberMe\ResponseListener (both 0), so the
 * session no longer gets the token and the deletion cookie replaces the fresh one; below SlidingLoginCookiesSubscriber
 * (10), whatever that one parked is overruled.
 */
final readonly class RememberMeSignInRaceGuard implements EventSubscriberInterface
{
    private const string GENERATION_ATTRIBUTE = '_msp_remember_me_sign_in_generation';

    public function __construct(
        private GetRememberMeGeneration $getRememberMeGeneration,
        private TokenStorageInterface $tokenStorage,
        private RememberMeHandlerInterface $rememberMeHandler,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => ['onLoginSuccess', 0],
            KernelEvents::RESPONSE => ['onKernelResponse', 5],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$event->getAuthenticatedToken() instanceof RememberMeToken || !$user instanceof UserAccount) {
            return;
        }

        $event->getRequest()->attributes->set(self::GENERATION_ATTRIBUTE, [$user, $user->rememberMeGeneration]);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $signedInWith = $request->attributes->get(self::GENERATION_ATTRIBUTE);

        if (!is_array($signedInWith)) {
            return;
        }

        $request->attributes->remove(self::GENERATION_ATTRIBUTE);
        [$user, $generation] = $signedInWith;
        assert($user instanceof UserAccount);

        try {
            $current = $this->getRememberMeGeneration->current($user->id);
        } catch (\Throwable $e) {
            // Cannot tell whether a sign-out happened meanwhile: fail safe - this request ends signed out (the visitor
            // is signed in again by their next request, the cookie is only deleted here, not revoked)
            $this->logger->warning('Remember-me sign-in could not re-check the sign-out generation, signing out', ['exception' => $e]);
            $current = null;
        }

        if ($current === $generation) {
            return;
        }

        $this->tokenStorage->setToken(null);
        $this->rememberMeHandler->clearRememberMeCookie();

        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }
    }
}
