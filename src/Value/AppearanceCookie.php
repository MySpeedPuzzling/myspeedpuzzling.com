<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * `msp_look=auto|light|dark`: the look chosen on this phone or in this browser (docs/features/dark-mode.md). Never on the
 * player: it is known before anybody signs in, and it stays after signing out. One word, nothing about anybody.
 *
 * Readable by the page's scripts (not HttpOnly): a page kept for Back tells the shell today's choice, not the one of the
 * day it was drawn (assets/native_appearance.js).
 */
final class AppearanceCookie
{
    public const string NAME = 'msp_look';

    private const int LIFETIME_SECONDS = 365 * 24 * 3600;

    public static function of(AppearanceSetting $setting, Request $request): Cookie
    {
        return Cookie::create(self::NAME)
            ->withValue($setting->value)
            // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
            ->withExpires(time() + self::LIFETIME_SECONDS)
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(false)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    /**
     * Automatic without a cookie and with a word nobody knows
     */
    public static function settingOf(Request $request): AppearanceSetting
    {
        // all(): get() throws on `msp_look[]=…`
        $value = $request->cookies->all()[self::NAME] ?? null;

        return is_string($value) ? AppearanceSetting::tryFrom($value) ?? AppearanceSetting::Auto : AppearanceSetting::Auto;
    }

    public static function isSentWith(Request $request): bool
    {
        return $request->cookies->has(self::NAME);
    }
}
