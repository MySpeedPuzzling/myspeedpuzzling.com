<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which app installation this WebView is (docs/features/mobile-apps/push-notifications.md "Devices"): set when the
 * `push` bridge component registers the phone, read on sign-out so that this phone stops getting the player's pushes.
 * HttpOnly - no page script needs it.
 */
final readonly class PushInstallationCookie
{
    public const string NAME = 'msp_push_installation';

    public const string PATTERN = '/^[A-Za-z0-9-]{8,64}$/';

    public static function create(Request $request, string $installationId, \DateTimeImmutable $now): Cookie
    {
        return Cookie::create(self::NAME)
            ->withValue($installationId)
            ->withExpires($now->modify('+2 years'))
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    public static function read(Request $request): null|string
    {
        $value = $request->cookies->get(self::NAME);

        return is_string($value) && preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }
}
