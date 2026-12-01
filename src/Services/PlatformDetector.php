<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Which shell the current request comes from (docs/features/mobile-apps/README.md D3). The apps are Hotwire Native
 * shells: their user agent carries `Hotwire Native iOS; Turbo Native iOS;` (Android: `… Android;`) and our own
 * `MySpeedPuzzling iOS;` / `MySpeedPuzzling Android;` prefix - any one of them is enough. assets/app.js,
 * assets/live_entry.js and live_results_controller.js test the same markers.
 */
final readonly class PlatformDetector
{
    private const array IOS_MARKERS = ['Hotwire Native iOS', 'Turbo Native iOS', 'MySpeedPuzzling iOS'];

    private const array ANDROID_MARKERS = ['Hotwire Native Android', 'Turbo Native Android', 'MySpeedPuzzling Android'];

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function detect(): Platform
    {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            return Platform::Web;
        }

        return self::fromRequest($request);
    }

    public static function fromRequest(Request $request): Platform
    {
        return self::fromUserAgent((string) $request->headers->get('User-Agent', ''));
    }

    public static function fromUserAgent(string $userAgent): Platform
    {
        foreach (self::IOS_MARKERS as $marker) {
            if (str_contains($userAgent, $marker)) {
                return Platform::Ios;
            }
        }

        foreach (self::ANDROID_MARKERS as $marker) {
            if (str_contains($userAgent, $marker)) {
                return Platform::Android;
            }
        }

        return Platform::Web;
    }

    public function isNativeApp(): bool
    {
        return $this->detect()->isNativeApp();
    }

    public function isWeb(): bool
    {
        return $this->detect() === Platform::Web;
    }

    public function isIos(): bool
    {
        return $this->detect() === Platform::Ios;
    }

    public function isAndroid(): bool
    {
        return $this->detect() === Platform::Android;
    }
}
