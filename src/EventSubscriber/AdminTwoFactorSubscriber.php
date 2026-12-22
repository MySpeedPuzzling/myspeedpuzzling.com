<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCookie;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Everything under /admin asks an admin for the second factor, whichever way they signed in (password, e-mailed code or
 * link, social, remember-me): docs/features/auth-hardening/admin-two-factor.md. By path, so a new admin page is covered
 * without doing anything. Community moderators, who reach the review queues there, are not asked.
 */
final readonly class AdminTwoFactorSubscriber implements EventSubscriberInterface
{
    public const string SETUP_ROUTE = 'admin_two_factor_setup';
    public const string CHALLENGE_ROUTE = 'admin_two_factor_challenge';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private AdminTwoFactorRepository $adminTwoFactorRepository,
        private AdminTwoFactorCookie $cookie,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'bool:ADMIN_TWO_FACTOR_ENABLED')]
        private bool $enabled,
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
            $this->enabled === false
            || $event->isMainRequest() === false
            || preg_match('#^/admin(/|$)#', rawurldecode($request->getPathInfo())) !== 1
            || in_array($request->attributes->get('_route'), [self::SETUP_ROUTE, self::CHALLENGE_ROUTE], true)
        ) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        if (!$user instanceof UserAccount || $this->retrieveLoggedUserProfile->getProfile()?->isAdmin !== true) {
            return;
        }

        $twoFactor = $this->adminTwoFactorRepository->findByUserId($user->userId);

        if ($twoFactor !== null && $this->cookie->isValid($twoFactor, $request)) {
            return;
        }

        $return = $this->whereTo($request);
        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate(
                $twoFactor === null ? self::SETUP_ROUTE : self::CHALLENGE_ROUTE,
                $return === null ? [] : ['return' => $return],
            ),
            Response::HTTP_SEE_OTHER,
        ));
    }

    /**
     * A form cannot be sent again after the code: back to the page it was on
     */
    private function whereTo(Request $request): null|string
    {
        if ($request->isMethodSafe()) {
            return ReturnUrl::tryFrom($request->getRequestUri())?->path;
        }

        $referer = (string) $request->headers->get('Referer');
        $origin = $request->getSchemeAndHttpHost() . '/';

        return str_starts_with($referer, $origin)
            ? ReturnUrl::tryFrom(substr($referer, strlen($origin) - 1))?->path
            : null;
    }
}
