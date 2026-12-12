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
 * The minimum build (`NATIVE_APP_MIN_BUILD_IOS / _ANDROID`, architecture review R3-4) targets one bad build of a version
 * (nothing enforces a version bump - a hotfix can ship as the same "1.0.0"): an app whose build token
 * (`; build/1116;`) is lower is too old as well, and so is one without the token (a binary from before it) - only while a
 * minimum build is set. Compared as integers; a minimum that is no number counts as off.
 *
 * Only GET pages. What must keep working for an old version: the shells' own configuration, the JSON the shells and the
 * widgets fetch (a "please update" page there would be unreadable - the widget would freeze), the legal and support
 * pages, sign-out. Every POST passes (push register, store purchases, the beacons).
 */
final readonly class NativeAppMinimumVersionSubscriber implements EventSubscriberInterface
{
    public const array ALWAYS_ALLOWED_ROUTES = [
        'native_path_configuration',
        // JSON the shells and the home-screen widgets fetch (the widgets' user agent has no build token)
        'native_widget_community',
        'native_widget_personal',
        'native_widget_open',
        'native_unread_counts',
        'native_store_apple_intro_eligibility',
        // POST anyway - named so a GET variant never gets the page either
        'native_visit_error',
        'native_js_error',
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
        #[Autowire(param: 'nativeAppMinBuildIos')]
        private string $minimumBuildIos = '',
        #[Autowire(param: 'nativeAppMinBuildAndroid')]
        private string $minimumBuildAndroid = '',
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
        if (!$event->isMainRequest() || $this->minimumIos === '' && $this->minimumAndroid === '' && $this->minimumBuildIos === '' && $this->minimumBuildAndroid === '') {
            return;
        }

        $request = $event->getRequest();
        $userAgent = (string) $request->headers->get('User-Agent', '');
        $platform = PlatformDetector::fromUserAgent($userAgent);
        [$minimum, $minimumBuild] = match ($platform) {
            Platform::Ios => [$this->minimumIos, $this->minimumBuildIos],
            Platform::Android => [$this->minimumAndroid, $this->minimumBuildAndroid],
            Platform::Web => ['', ''],
        };

        $tooOld = ($minimum !== '' && self::isTooOld(PlatformDetector::appVersion($userAgent), $minimum))
            || self::isBuildTooOld(PlatformDetector::appBuild($userAgent), $minimumBuild);

        if (!$tooOld) {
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

    /**
     * Off for an empty minimum or one that is no number; a binary without the build token is older than any minimum
     */
    public static function isBuildTooOld(null|string $build, string $minimum): bool
    {
        if (preg_match('~^[0-9]{1,10}$~', $minimum) !== 1) {
            return false;
        }

        return $build === null || (int) $build < (int) $minimum;
    }
}
