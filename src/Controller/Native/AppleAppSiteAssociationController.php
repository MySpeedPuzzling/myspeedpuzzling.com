<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeConfigurationCache;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The iOS app's association with this site (docs/features/mobile-apps/links-and-quick-actions.md):
 *
 * - `applinks`: universal links - the short list of NativeAppLinks opens in the app instead of Safari;
 * - `webcredentials`: lets ASWebAuthenticationSession hand the social sign-in back through the claimed https callback
 *   `/native/auth/callback` (social-sign-in.md, "Verified https callback") - Apple allows an https callback only for a
 *   host associated as web credentials domain.
 *
 * Apple's CDN fetches it (https, no redirects, `application/json`) when the app is installed and about once a day
 * after; production and the sandbox serve the same content (one bundle id). Same for every visitor: public, cacheable.
 */
final class AppleAppSiteAssociationController extends AbstractController
{
    /** Team id + bundle id: printed in every signed build, not a secret (ios/project.yml). */
    public const string APP_ID = 'XBVR8YE2W6.com.myspeedpuzzling.app';

    private const int MAX_AGE = 3600;

    public function __construct(
        private readonly NativeConfigurationCache $configuration,
    ) {
    }

    #[Route(
        path: '/.well-known/apple-app-site-association',
        name: 'apple_app_site_association',
        methods: ['GET', 'HEAD'],
    )]
    public function __invoke(): JsonResponse
    {
        $response = new JsonResponse([
            'applinks' => [
                'details' => [
                    [
                        'appIDs' => [self::APP_ID],
                        'components' => $this->configuration->appleComponents(),
                    ],
                ],
            ],
            'webcredentials' => [
                'apps' => [self::APP_ID],
            ],
        ]);

        return self::publicJson($response, self::MAX_AGE);
    }

    public static function publicJson(JsonResponse $response, int $maxAge): JsonResponse
    {
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $response->headers->set('Content-Type', 'application/json');
        $response->setPublic();
        $response->setMaxAge($maxAge);
        $response->setSharedMaxAge($maxAge);
        $response->headers->set('X-Robots-Tag', 'noindex');
        // Same content for every visitor: keep the session listener from making it private
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
