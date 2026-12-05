<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\Native\NativeRouteName;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeNavTiming;
use SpeedPuzzling\Web\Value\NetworkRegion;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' navigation timing beacon (docs/features/mobile-apps/native-chrome.md "Navigation timing"): the inline script
 * at the end of `base.html.twig` - rendered only in the apps - measures how long a tap waits for drawn content and posts
 * the samples here in batches of at most 10 when the page is hidden or left.
 *
 * Like the JS error beacon: apps only (404 otherwise), size-capped, rate-limited per IP, always 204, no CSRF token (it
 * changes nothing; a forged report is a log line). One **info** line per sample on the `native_timing` channel - Loki
 * only, never Sentry (the channel is excluded there). Labels only: the route name (never the path), the platform, the
 * app's version and build, and a continent (NetworkRegion, from the signed-in player's profile country or time zone).
 * Never the IP, a player id or anything else that points at a person.
 */
final class NativeNavTimingController extends AbstractController
{
    private const int MAX_PAYLOAD_BYTES = 4096;

    public function __construct(
        #[Autowire(service: 'monolog.logger.native_timing')]
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $nativeNavTimingIpLimiter,
        readonly private NativeRouteName $routeName,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/nav-timing',
        name: 'native_nav_timing',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');
        $platform = PlatformDetector::fromUserAgent($userAgent);

        if ($platform->isNativeApp() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->nativeNavTimingIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $samples = NativeNavTiming::listFromPayload(json_decode(substr($request->getContent(), 0, self::MAX_PAYLOAD_BYTES), associative: true));

        if ($samples === []) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $labels = [
            'platform' => $platform->value,
            'app_version' => PlatformDetector::appVersion($userAgent),
            'app_build' => PlatformDetector::appBuild($userAgent),
            'region' => ($profile === null ? NetworkRegion::Unknown : NetworkRegion::forPlayer($profile->countryCode, $profile->timezone))->value,
        ];

        foreach ($samples as $sample) {
            $this->logger->info('App navigation timing', [
                'kind' => $sample->kind,
                'action' => $sample->action,
                'source' => $sample->source,
                'navigation_type' => $sample->navigationType,
                'route' => $sample->path !== '' ? $this->routeName->of($sample->path) : 'unknown',
                ...$labels,
                ...$sample->durations,
            ]);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
