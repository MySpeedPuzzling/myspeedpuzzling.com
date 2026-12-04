<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which callback the apps' social sign-in may use, per platform (docs/features/mobile-apps/social-sign-in.md,
 * "Callback policy"; docs/features/feature_flags.md):
 *
 * - `NATIVE_AUTH_HTTPS_CALLBACK_IOS` / `_ANDROID`: `begin` tells the shell to use the claimed https callback - only a
 *   shell that advertises it can (bridge component `social-sign-in-https` in its user agent).
 * - `NATIVE_AUTH_SCHEME_FALLBACK_IOS` / `_ANDROID`: whether `start` accepts the custom-scheme mode at all. Off = the
 *   downgrade is closed for that platform: nobody - our own shell's fallback included - can get a token through the
 *   custom scheme any app can claim. The platform here is the SYSTEM BROWSER's (the start URL's user agent): an app
 *   cannot dress Safari's sign-in sheet up as Android, nor Chrome's tab as iOS, so lying in `begin` does not help.
 *   Anything that is not Android counts as iOS (an iPad's Safari reports a Mac).
 *
 * Stateless (worker mode).
 */
final readonly class NativeAuthCallbackPolicy
{
    /** Advertised by shells that can receive the https callback (iOS 17.4+, Android with Auth Tab). */
    public const string HTTPS_BRIDGE_COMPONENT = 'social-sign-in-https';

    public function __construct(
        private bool $nativeAuthHttpsCallbackIos,
        private bool $nativeAuthHttpsCallbackAndroid,
        private bool $nativeAuthSchemeFallbackIos,
        private bool $nativeAuthSchemeFallbackAndroid,
    ) {
    }

    /** At `begin` (the app's WebView): ask the shell for the https callback? */
    public function offersHttps(Request $begin): bool
    {
        if (PlatformDetector::requestHasBridgeComponent($begin, self::HTTPS_BRIDGE_COMPONENT) === false) {
            return false;
        }

        return match (PlatformDetector::fromRequest($begin)) {
            Platform::Ios => $this->nativeAuthHttpsCallbackIos,
            Platform::Android => $this->nativeAuthHttpsCallbackAndroid,
            Platform::Web => false,
        };
    }

    /**
     * At `begin` (the app's WebView, its own platform): does the custom-scheme fallback exist for this shell? Told to the
     * shell as `schemeFallback`, so it switches to the scheme after a cancelled https attempt only where `start` would
     * accept it - with the fallback closed, that switch would only lead to the "Update the app" refusal (R3-2).
     */
    public function offersSchemeFallback(Request $begin): bool
    {
        return match (PlatformDetector::fromRequest($begin)) {
            Platform::Ios => $this->nativeAuthSchemeFallbackIos,
            Platform::Android => $this->nativeAuthSchemeFallbackAndroid,
            Platform::Web => false,
        };
    }

    /** At `start` (the system browser): is the custom-scheme mode allowed on this platform? */
    public function allowsScheme(Request $start): bool
    {
        return self::systemBrowserPlatform($start) === Platform::Android
            ? $this->nativeAuthSchemeFallbackAndroid
            : $this->nativeAuthSchemeFallbackIos;
    }

    public static function systemBrowserPlatform(Request $request): Platform
    {
        return str_contains((string) $request->headers->get('User-Agent'), 'Android') ? Platform::Android : Platform::Ios;
    }
}
