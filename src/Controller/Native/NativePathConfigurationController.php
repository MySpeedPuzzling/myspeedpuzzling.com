<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeConfigurationCache;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' path configuration (NativePathConfiguration, built once per release: NativeConfigurationCache). Same
 * answer for every app of a platform: cached 5 minutes, shared caches included. Not localized, not for search engines
 * (robots.txt disallows /native/).
 */
final class NativePathConfigurationController extends AbstractController
{
    public const int MAX_AGE = 300;

    public function __construct(
        readonly private NativeConfigurationCache $configuration,
    ) {
    }

    #[Route(
        path: '/native/path-configuration/{platform}_v1.json',
        name: 'native_path_configuration',
        requirements: ['platform' => 'ios|android'],
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(string $platform): JsonResponse
    {
        $response = new JsonResponse($this->configuration->pathConfiguration(Platform::from($platform)));
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->setSharedMaxAge(self::MAX_AGE);
        $response->headers->set('X-Robots-Tag', 'noindex');
        // Same content for every visitor: keep the session listener from making it private
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
