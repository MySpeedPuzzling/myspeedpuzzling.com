<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;

/**
 * How the system browser hands the result of the apps' social sign-in back to the app
 * (docs/features/mobile-apps/social-sign-in.md, "Verified https callback").
 *
 * - `Https`: `https://<this site>/native/auth/callback?…` - a URL only our own app can receive: iOS
 *   ASWebAuthenticationSession `.https(host:path:)` (17.4+, the host is the app's associated `webcredentials` domain),
 *   Android Auth Tab with an https redirect (Chrome 137+, verified through Digital Asset Links). No other app on the
 *   phone can catch it.
 * - `Scheme`: the custom scheme `com.myspeedpuzzling.app:/native-auth?…` - the fallback for shells that cannot use
 *   the https callback (iOS before 17.4, Android without Auth Tab, binaries built before it). Any app can claim a
 *   custom scheme, so this mode keeps the confirmation page as its defence.
 *
 * The shell asks for `Https` by adding `callback=https` to the start URL it builds; anything else is `Scheme`, so an
 * old binary keeps working unchanged.
 */
enum NativeAuthCallback: string
{
    case Scheme = 'scheme';
    case Https = 'https';

    public const string HTTPS_PATH = '/native/auth/callback';

    public static function fromQueryValue(mixed $value): self
    {
        return $value === self::Https->value ? self::Https : self::Scheme;
    }

    /**
     * @param array<string, string> $query
     * @param string $httpsCallbackUrl the absolute URL of the route `native_auth_callback` on this site
     */
    public function url(array $query, string $httpsCallbackUrl): string
    {
        if ($this === self::Https) {
            return $httpsCallbackUrl . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return NativeAuthBinding::callbackUrl($query);
    }
}
