<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a logged search was typed (docs/features/search-query-log.md). The platform column tells the web from the apps:
 * in the apps the site search is the native search screen (its typing asks the same site_search_results endpoint).
 */
enum SearchSurface: string
{
    /** The site search: the web overlay, the /search page and the apps' native search screen */
    case SiteSearch = 'site_search';
    /** The puzzle database's search field (PuzzleSearch live component) */
    case PuzzleSearch = 'puzzle_search';
}
