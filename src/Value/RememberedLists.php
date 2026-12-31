<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lists of "Remember my filters" that the server filters (docs/design-system/filters.md), as assets/remembered_lists.js knows them.
 */
final class RememberedLists
{
    /** list => every filter its address can hold, also those that are never kept (the search, an event) */
    public const array FILTERS = [
        'results' => ['category', 'first_try', 'unboxed', 'sort', 'placing', 'brand', 'artist', 'pieces', 'team', 'search', 'relax', 'from', 'to', 'speed', 'than', 'unit', 'difficulty'],
        'marketplace' => ['search', 'manufacturer', 'artist', 'piecesMin', 'piecesMax', 'listingType', 'priceMin', 'priceMax', 'condition', 'shipToMyCountry', 'sellerCountry', 'sort', 'myOffers', 'onMyWishlist', 'difficulty', 'event', 'onlyBringing'],
        'puzzles' => ['brand', 'search', 'pieces', 'tag', 'artist', 'difficultyTiers', 'sortBy', 'list', 'period'],
        'times' => ['first_try', 'unboxed', 'favorites', 'mine', 'country'],
        'rating' => ['search', 'country', 'onlyFavorites'],
        'insights' => ['period', 'year', 'from', 'to', 'pieces', 'results', 'brands', 'difficulty', 'events', 'unboxed', 'shelf', 'weekdays', 'personality', 'traits', 'timeOfDay'],
        'players' => ['scope', 'active', 'events', 'swaps', 'instagram', 'sort', 'period', 'kind'],
        'records' => ['period', 'from', 'to', 'country', 'first_try', 'unboxed'],
        'level' => ['country', 'favorites', 'period'],
        'achievement-points' => ['country', 'favorites'],
        'karma' => ['kind', 'country', 'favorites', 'period'],
    ];

    /** A board or numbers: filtered they look like the whole, so the line about last time stands there after a reload too */
    public const array ALWAYS_SAID = ['times', 'rating', 'insights', 'players', 'records', 'level', 'achievement-points', 'karma'];

    /** list => what no cookie says (RememberedFiltersCookie): "Only puzzles from my ..." names a collection of one's own */
    public const array IN_NO_COOKIE = ['puzzles' => ['list']];
}
