<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Security\SocialLoginAuthenticator;
use SpeedPuzzling\Web\Services\TwoFactor\SocialSignInCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorPending;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Remembers which way somebody signed in, for the second factor: a social sign-in is not asked for a code
 * (SocialSignInCookie), a password, an e-mailed code or a link is - also on a device that was signed in socially before.
 * The remember-me cookie only continues what there was. In the session too, for turning two-factor on later.
 */
final readonly class SocialSignInSubscriber implements EventSubscriberInterface
{
    public const string SESSION_KEY = '_msp_social_sign_in';

    private const string COOKIES_ATTRIBUTE = '_msp_social_sign_in_cookies';

    public function __construct(
        private TwoFactorPending $twoFactorPending,
        private TwoFactorRepository $twoFactorRepository,
        private SocialSignInCookie $cookie,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => ['onLoginSuccess', 0],
            // Not on the event's response: a controller that signs somebody in answers with its own
            KernelEvents::RESPONSE => ['onKernelResponse', 10],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (
            $this->twoFactorPending->enabled === false
            || !$user instanceof UserAccount
            || $event->getFirewallName() !== 'main'
            || $event->getAuthenticatedToken() instanceof RememberMeToken
        ) {
            return;
        }

        $request = $event->getRequest();
        $social = $event->getAuthenticator() instanceof SocialLoginAuthenticator;

        if ($social) {
            $request->getSession()->set(self::SESSION_KEY, true);
            $twoFactor = $this->twoFactorRepository->findByUserId($user->userId);
            $request->attributes->set(self::COOKIES_ATTRIBUTE, $twoFactor === null ? [] : [$this->cookie->issue($twoFactor, $user, $request)]);

            return;
        }

        $request->getSession()->remove(self::SESSION_KEY);
        $expired = [];

        foreach ($request->cookies->keys() as $name) {
            if (str_starts_with((string) $name, SocialSignInCookie::NAME_PREFIX)) {
                // Gone for the rest of this request as well
                $request->cookies->remove((string) $name);
                $expired[] = Cookie::create((string) $name, null, 1, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
            }
        }

        $request->attributes->set(self::COOKIES_ATTRIBUTE, $expired);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $cookies = $event->getRequest()->attributes->get(self::COOKIES_ATTRIBUTE);

        if ($event->isMainRequest() === false || !is_array($cookies)) {
            return;
        }

        foreach ($cookies as $cookie) {
            if ($cookie instanceof Cookie) {
                $event->getResponse()->headers->setCookie($cookie);
            }
        }
    }
}
