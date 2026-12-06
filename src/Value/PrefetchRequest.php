<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * A request made ahead of a tap that may never come: a browser's prefetch or prerender (`Sec-Purpose: prefetch`,
 * `prefetch;prerender`), Turbo's hover prefetch (`X-Sec-Purpose: prefetch`) or an older browser's `Purpose: prefetch`.
 * A GET that changes something for the player (the notifications page, the bell's dropdown and a conversation mark
 * things read) skips that part for such a request - nobody has seen the page yet
 * (docs/features/mobile-apps/native-chrome.md "Considered and not done": prefetch).
 */
final class PrefetchRequest
{
    private const array HEADERS = ['Sec-Purpose', 'X-Sec-Purpose', 'Purpose', 'X-Purpose', 'X-Moz'];

    public static function is(Request $request): bool
    {
        foreach (self::HEADERS as $header) {
            $value = $request->headers->get($header);

            if ($value === null) {
                continue;
            }

            // A structured-header list: `prefetch`, `prefetch;prerender`, `prefetch, anonymous-client-ip`
            foreach (preg_split('/[;,]/', strtolower($value)) ?: [] as $token) {
                if (trim($token) === 'prefetch') {
                    return true;
                }
            }
        }

        return false;
    }
}
