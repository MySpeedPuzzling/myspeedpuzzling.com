<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Your account has been deleted" on the apps' guest Home (docs/features/account-deletion.md "In the apps").
 *
 * Deleting the account an app is signed in to signs the app out, and a shell with `auth-state` on Android answers that
 * sign-out by landing at Home (`TabStartOver.plan`, `landAtHome`) within 2 s - the goodbye page is hardly seen. So the
 * deletion's redirect leaves this marker and the guest Home (`native_welcome`) says it. The session cannot carry it:
 * the deletion signs out and the account's session goes with it.
 *
 * A flag only - nothing about the account (no id, e-mail or name), HttpOnly, SameSite=Lax, sent only to the apps' own
 * pages (`/native/`). Fresh (VALUE) it lives LIFETIME_SECONDS; the first page that shows it does not clear it but
 * re-sets it as SHOWN for GRACE_SECONDS - a GET changes no state for good (Hotwire iOS #274 re-requests a redirect's
 * target, restore visits, Android's start-over of the tab in front), so a repeated request of the same landing still
 * shows it. A SHOWN marker is never re-set, so the grace never grows; then the browser drops it.
 */
final readonly class AccountDeletedNoticeCookie
{
    public const string NAME = 'msp_account_deleted';

    public const string VALUE = '1';

    public const string SHOWN = 'shown';

    /** For the landing right after the deletion, nothing later */
    public const int LIFETIME_SECONDS = 120;

    /** After the first show: repeated requests of the same landing, a reload at most */
    public const int GRACE_SECONDS = 10;

    public const string PATH = '/native/';

    public static function create(Request $request): Cookie
    {
        return self::cookie($request, self::VALUE, self::LIFETIME_SECONDS);
    }

    /**
     * The notice is to be shown (fresh or within the grace after its first show)
     */
    public static function isPresent(Request $request): bool
    {
        return in_array($request->cookies->get(self::NAME), [self::VALUE, self::SHOWN], true);
    }

    /**
     * Shown now: a fresh marker becomes SHOWN for GRACE_SECONDS; one already shown is left to expire
     */
    public static function markShown(Request $request, Response $response): void
    {
        if ($request->cookies->get(self::NAME) === self::VALUE) {
            $response->headers->setCookie(self::cookie($request, self::SHOWN, self::GRACE_SECONDS));
        }
    }

    /**
     * Signed in again: no later sign-out may claim a deletion
     */
    public static function clear(Request $request, Response $response): void
    {
        $response->headers->clearCookie(
            self::NAME,
            path: self::PATH,
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private static function cookie(Request $request, string $value, int $seconds): Cookie
    {
        return Cookie::create(
            self::NAME,
            $value,
            // @phpstan-ignore clock.systemTime (cookie expiry: the WebView judges it on its own real clock)
            expire: time() + $seconds,
            path: self::PATH,
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}
