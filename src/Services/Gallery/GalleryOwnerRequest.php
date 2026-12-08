<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * What every owner route of galleries asks first (docs/features/galleries.md §6.1): the flag (off = 404 before anything
 * is read), the signed-in player's profile, and for a change the CSRF token and the `gallery_write` limiter (300 an hour
 * per player - add / visibility spam, §4.3; the album's order has its own `gallery_reorder`, 120 a minute: every drag or
 * arrow tap saves it). The caller has run denyAccessUnlessGranted() already.
 */
readonly final class GalleryOwnerRequest
{
    public const string CSRF_TOKEN_ID = 'gallery-manage';

    public function __construct(
        private GalleriesFeature $galleriesFeature,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private RateLimiterFactoryInterface $galleryWriteLimiter,
        private RateLimiterFactoryInterface $galleryReorderLimiter,
    ) {
    }

    /**
     * @throws NotFoundHttpException while galleries are off
     */
    public function ensureEnabled(): void
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw new NotFoundHttpException();
        }
    }

    public function owner(): null|PlayerProfile
    {
        return $this->retrieveLoggedUserProfile->getProfile();
    }

    /**
     * A change: the form's (or the `X-CSRF-Token` header's) token and the limiter
     *
     * @throws AccessDeniedHttpException
     * @throws TooManyRequestsHttpException
     */
    public function checkWrite(Request $request, PlayerProfile $owner): void
    {
        $this->checkToken($request);
        $this->limitWrite($owner);
    }

    /**
     * Saving an album's order (ReorderGalleryController): the header's token and the order's own limiter - arranging a
     * large album with the arrows is many saves, and none of them may spend the other changes' budget
     *
     * @throws AccessDeniedHttpException
     * @throws TooManyRequestsHttpException
     */
    public function checkReorder(Request $request, PlayerProfile $owner): void
    {
        $this->checkToken($request);

        if ($this->galleryReorderLimiter->create($owner->playerId)->consume()->isAccepted() === false) {
            throw new TooManyRequestsHttpException();
        }
    }

    /**
     * A change through a Symfony form (New / Edit gallery): the form checked its own CSRF token, the limiter is ours
     *
     * @throws TooManyRequestsHttpException
     */
    public function limitWrite(PlayerProfile $owner): void
    {
        if ($this->galleryWriteLimiter->create($owner->playerId)->consume()->isAccepted() === false) {
            throw new TooManyRequestsHttpException();
        }
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function checkToken(Request $request): void
    {
        $token = $request->headers->get('X-CSRF-Token') ?? $request->request->getString('_token');

        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token)) === false) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * Owner pages list the player's private finishes and the state of their links: never kept by any cache, never indexed
     */
    public static function ownersOnly(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
