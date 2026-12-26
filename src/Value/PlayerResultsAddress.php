<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * What an address of a player's results may say: the search, the filters and the order of the list
 * (Component\PlayerSolvedPuzzles keeps them in the address; PlayerResultsControllerTest compares the two). Until December
 * 2026 the list stood on the profile, so a saved profile address with one of these leads to the results.
 */
final class PlayerResultsAddress
{
    public const array PARAMETERS = [
        'category', 'first_try', 'unboxed', 'sort', 'placing', 'brand', 'artist', 'pieces', 'team',
        'search', 'relax', 'from', 'to', 'speed', 'than', 'unit', 'difficulty',
    ];

    public static function isAskedForBy(Request $request): bool
    {
        return array_intersect(array_keys($request->query->all()), self::PARAMETERS) !== [];
    }
}
