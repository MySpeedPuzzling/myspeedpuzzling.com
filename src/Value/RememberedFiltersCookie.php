<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * "Remember my filters" (docs/design-system/filters.md) for a page the browser loads itself: a reload, a pull to refresh, a typed address. No
 * script can add a header to that request, so the browser's entry stands in a cookie too, sent to the list's own address alone and written
 * by the page (assets/remembered_cookie.js). Never the private filters nor what was typed.
 *
 * Only for a page of whoever is signed in: whoever reads it asks isOf(), or whether the list is theirs. A guest's page is the same with it and without, a shared cache keeps it.
 */
final readonly class RememberedFiltersCookie
{
    public const string PREFIX = 'msp_kept_';

    private const int LONGEST = 2000;

    public static function read(Request $request, string $list): null|RememberedFilters
    {
        // all(): get() throws on `msp_kept_x[]=…`
        $value = $request->cookies->all()[self::PREFIX . str_replace('-', '_', $list)] ?? null;

        // Turbo's own requests carry it too: a link says what was kept in a header, and Back shows the list as it was left. An old browser
        // does not say what it asks for: it loads the page as without a cookie
        if (
            is_string($value) === false
            || strlen($value) > self::LONGEST
            || $request->isMethod('GET') === false
            || $request->headers->get('Sec-Fetch-Mode') !== 'navigate'
        ) {
            return null;
        }

        $kept = RememberedFilters::fromJson($value);

        if ($kept === null || $kept->hasPrivate() || $kept->names(RememberedLists::IN_NO_COOKIE[$list] ?? [])) {
            return null;
        }

        $names = RememberedLists::FILTERS[$list];
        $address = $request->query->all();

        // A filter in the address wins. A page loaded again has the kept ones there by now
        return array_intersect_key($address, array_flip($names)) === [] || ($kept->again && $kept->isIn($address, $names)) ? $kept : null;
    }
}
