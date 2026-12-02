<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * The emergency brake for old app versions (V1-PLAN.md WP14, §5.4; docs/features/feature_flags.md
 * "NATIVE_APP_MIN_VERSION_IOS / _ANDROID"): an app whose own version (`MySpeedPuzzling iOS/1.0.0;`) is lower than the
 * configured minimum gets a "please update" page instead of every page - an ordinary 200 page the shell shows like
 * any other, so it needs no native code. Off while the minimum is empty (the default). A shell without our version
 * prefix counts as older than any minimum.
 *
 * Pages that must keep working for an old version: the shells' own configuration, the legal and support pages, sign-out.
 */
final readonly class NativeAppMinimumVersionSubscriber implements EventSubscriberInterface
{
    public const array ALWAYS_ALLOWED_ROUTES = [
        'native_path_configuration',
        'privacy_policy',
        'terms_of_service',
        'data_deletion',
        'contact',
        'logout',
    ];

    public function __construct(
        private Environment $twig,
        #[Autowire(param: 'nativeAppMinVersionIos')]
        private string $minimumIos,
        #[Autowire(param: 'nativeAppMinVersionAndroid')]
        private string $minimumAndroid,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // After the router (32) and the firewall (8): the page is rendered like any other
            KernelEvents::REQUEST => ['onKernelRequest', 0],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->minimumIos === '' && $this->minimumAndroid === '') {
            return;
        }

        $request = $event->getRequest();
        $userAgent = (string) $request->headers->get('User-Agent', '');
        $platform = PlatformDetector::fromUserAgent($userAgent);
        $minimum = match ($platform) {
            Platform::Ios => $this->minimumIos,
            Platform::Android => $this->minimumAndroid,
            Platform::Web => '',
        };

        if ($minimum === '' || !self::isTooOld(PlatformDetector::appVersion($userAgent), $minimum)) {
            return;
        }

        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        if (in_array($route, self::ALWAYS_ALLOWED_ROUTES, true) || $request->getMethod() !== 'GET') {
            return;
        }

        $response = new Response($this->twig->render('native/update_required.html.twig', [
            'platform' => $platform,
        ]));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        $event->setResponse($response);
    }

    public static function isTooOld(null|string $version, string $minimum): bool
    {
        return $version === null || version_compare($version, $minimum, '<');
    }
}
