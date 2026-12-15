<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Component\HttpFoundation\Request;

/**
 * The language somebody chose, as opposed to the one a page's URL happens to be in: the signed-in player's saved one,
 * else the `msp_locale` cookie (a guest's choice in the apps' menu or on a sign-in page). Null = never chosen.
 */
final readonly class NativeLanguage
{
    public static function chosen(null|PlayerProfile $profile, Request $request): null|string
    {
        foreach ([$profile?->locale, $request->cookies->get(NativeAuthPageSubscriber::LOCALE_COOKIE)] as $locale) {
            if (is_string($locale) && in_array($locale, PreferredLocale::LOCALES, true)) {
                return $locale;
            }
        }

        return null;
    }
}
