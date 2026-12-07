<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Your account has been deleted" on the apps' guest Home (docs/features/account-deletion.md "In the apps").
 *
 * Deleting the account an app is signed in to signs the app out, and the Android shell answers that sign-out by landing
 * at Home (`TabStartOver.plan`, `landAtHome`) within 2 s - the goodbye page is hardly seen. So the deletion's redirect
 * leaves this marker and the guest Home (`native_welcome`) says it once. The session cannot carry it: the deletion
 * signs out and the account's session goes with it.
 *
 * A flag only - nothing about the account (no id, e-mail or name), short-lived (the browser drops it after
 * LIFETIME_SECONDS), HttpOnly, SameSite=Lax, sent only to the apps' own pages (`/native/`), and cleared by the first
 * page that shows it.
 */
final readonly class AccountDeletedNoticeCookie
{
    public const string NAME = 'msp_account_deleted';

    public const string VALUE = '1';

    /** For the landing right after the deletion, nothing later */
    public const int LIFETIME_SECONDS = 120;

    public const string PATH = '/native/';

    public static function create(Request $request): Cookie
    {
        return Cookie::create(
            self::NAME,
            self::VALUE,
            // @phpstan-ignore clock.systemTime (cookie expiry: the WebView judges it on its own real clock)
            expire: time() + self::LIFETIME_SECONDS,
            path: self::PATH,
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    public static function isPresent(Request $request): bool
    {
        return $request->cookies->has(self::NAME);
    }

    /**
     * Gone with the first page that read it: shown once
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
}
