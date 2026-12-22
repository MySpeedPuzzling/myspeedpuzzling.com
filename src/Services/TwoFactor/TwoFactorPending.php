<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\EventSubscriber\SlidingLoginCookiesSubscriber;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Signed in, but the code of the second factor is still missing on this device. Until it is given the visitor is a guest
 * for everything that shows or counts something (RetrieveLoggedUserProfile answers null), and TwoFactorSubscriber lets
 * them reach the code page and little else.
 */
final readonly class TwoFactorPending
{
    private const string ATTRIBUTE = '_two_factor_pending';

    public function __construct(
        private RequestStack $requestStack,
        private TwoFactorRepository $twoFactorRepository,
        private TwoFactorCookie $cookie,
        #[Autowire(env: 'bool:TWO_FACTOR_ENABLED')]
        public bool $enabled,
    ) {
    }

    /**
     * Whether somebody can be signed in at all - asking the token storage would start a session for every guest
     */
    public function mayBeSignedIn(Request $request): bool
    {
        return $request->hasPreviousSession() || $request->cookies->has(SlidingLoginCookiesSubscriber::REMEMBER_ME_COOKIE);
    }

    public function check(UserAccount $user, Request $request): null|TwoFactor
    {
        if ($this->enabled === false) {
            return null;
        }

        $twoFactor = $this->twoFactorRepository->findByUserId($user->userId);

        if ($twoFactor !== null && $this->cookie->isValid($twoFactor, $request, self::opensPage($request)) === false) {
            $request->attributes->set(self::ATTRIBUTE, true);
        }

        return $twoFactor;
    }

    public static function wantsHtml(Request $request): bool
    {
        return str_contains((string) $request->headers->get('Accept', 'text/html'), 'text/html')
            && $request->isXmlHttpRequest() === false;
    }

    private static function opensPage(Request $request): bool
    {
        return $request->isMethodSafe()
            && $request->headers->has('Turbo-Frame') === false
            && self::wantsHtml($request);
    }

    public function isPending(): bool
    {
        return $this->requestStack->getMainRequest()?->attributes->get(self::ATTRIBUTE) === true;
    }
}
