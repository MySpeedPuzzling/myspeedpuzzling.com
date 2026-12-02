<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds an app's social sign-in to the WebView that started it (docs/features/mobile-apps/social-sign-in.md): `begin`
 * puts a random verifier into an HttpOnly cookie of the app's WebView and hands out only its S256 challenge, which
 * travels through the system browser into the OAuth state and the hand-off. `complete` accepts a hand-off only from the
 * WebView whose cookie hashes to that challenge - a token caught by another app through the custom scheme, or an
 * attacker's own token pushed to a victim (session swap), is worth nothing without it.
 *
 * Stateless helpers only (worker mode: nothing kept between requests).
 */
final class NativeAuthBinding
{
    /** The app id, reverse-DNS as RFC 8252 §7.1 recommends; ios SocialSignInComponent and android NativeSignIn match it. */
    public const string CALLBACK_SCHEME = 'com.myspeedpuzzling.app';

    public const string CALLBACK_URI = self::CALLBACK_SCHEME . ':/native-auth';

    /** On https the `__Host-` prefix: Secure, Path=/, no Domain - no sibling subdomain can plant one. */
    private const string SECURE_COOKIE_NAME = '__Host-msp_native_auth';

    private const string PLAIN_COOKIE_NAME = 'msp_native_auth';

    private const int COOKIE_LIFETIME_SECONDS = 600;

    /**
     * The SYSTEM browser's handle on a sign-in waiting for the player's click on the confirmation page
     * (NativeAuthConfirmController). SameSite=Lax, not Strict: the browser reaches the page through a redirect chain
     * that started at the provider (a cross-site navigation), and a Strict cookie set on that chain would be withheld
     * from the page itself. A cross-site POST (the only thing Lax lets through less than Strict would matter for) never
     * carries it either way.
     */
    private const string SECURE_CONFIRMATION_COOKIE_NAME = '__Host-msp_native_confirm';

    private const string PLAIN_CONFIRMATION_COOKIE_NAME = 'msp_native_confirm';

    /** Every cookie of the apps' social sign-in - kept out of Sentry (NativeAuthSentryScrubber). */
    public const array COOKIE_NAMES = [
        self::SECURE_COOKIE_NAME,
        self::PLAIN_COOKIE_NAME,
        self::SECURE_CONFIRMATION_COOKIE_NAME,
        self::PLAIN_CONFIRMATION_COOKIE_NAME,
    ];

    public static function newVerifier(): string
    {
        return self::base64Url(random_bytes(32));
    }

    /** The confirmation form's synchronizer token (43 base64url characters - never mistaken for a hand-off token). */
    public static function newCsrfNonce(): string
    {
        return self::base64Url(random_bytes(32));
    }

    public static function challengeOf(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    public static function isChallenge(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{43}$/', $value) === 1;
    }

    public static function verifierCookie(Request $request, string $verifier): Cookie
    {
        return Cookie::create(
            name: self::cookieName($request),
            value: $verifier,
            // Real time: the browser expires the cookie on its own clock
            // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
            expire: time() + self::COOKIE_LIFETIME_SECONDS,
            path: '/',
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }

    public static function clearVerifierCookie(Request $request, Response $response): void
    {
        $response->headers->clearCookie(
            self::cookieName($request),
            '/',
            null,
            $request->isSecure(),
            true,
            Cookie::SAMESITE_STRICT,
        );
    }

    public static function confirmationCookie(Request $request, string $id, int $lifetimeSeconds): Cookie
    {
        return Cookie::create(
            name: self::confirmationCookieName($request),
            value: $id,
            // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
            expire: time() + $lifetimeSeconds,
            path: '/',
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    public static function clearConfirmationCookie(Request $request, Response $response): void
    {
        $response->headers->clearCookie(
            self::confirmationCookieName($request),
            '/',
            null,
            $request->isSecure(),
            true,
            Cookie::SAMESITE_LAX,
        );
    }

    public static function confirmationIdFrom(Request $request): null|string
    {
        $id = $request->cookies->get(self::confirmationCookieName($request));

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Whether this request carries the verifier whose challenge the hand-off was bound to.
     */
    public static function holds(Request $request, string $challenge): bool
    {
        $verifier = $request->cookies->get(self::cookieName($request));

        if (!is_string($verifier) || preg_match('/^[A-Za-z0-9_-]{43}$/', $verifier) !== 1) {
            return false;
        }

        return hash_equals($challenge, self::challengeOf($verifier));
    }

    /**
     * @param array<string, string> $query
     */
    public static function callbackUrl(array $query): string
    {
        return self::CALLBACK_URI . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function confirmationCookieName(Request $request): string
    {
        return $request->isSecure() ? self::SECURE_CONFIRMATION_COOKIE_NAME : self::PLAIN_CONFIRMATION_COOKIE_NAME;
    }

    private static function cookieName(Request $request): string
    {
        return $request->isSecure() ? self::SECURE_COOKIE_NAME : self::PLAIN_COOKIE_NAME;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
