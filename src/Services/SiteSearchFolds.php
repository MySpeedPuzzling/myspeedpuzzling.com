<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

/**
 * SearchText::fold() of a whole list at once for the site search (docs/features/site-search.md): every keystroke
 * matches the typed words against the folded text of every public event, series and organization, and folding costs
 * ~35 µs a text (100 ms for 3,000) while the texts barely change between keystrokes.
 *
 * The folds of a list are kept in the cache pool `site_search_folds_cache` under the hash of the exact texts - a changed,
 * added or removed name is another list, folded afresh. Only folds of the texts are kept (public names and places);
 * which rows are visible is decided by each request's own SQL. No state in the service (worker mode); a cache that
 * fails is a fold in place.
 */
readonly final class SiteSearchFolds
{
    private const int TTL_SECONDS = 86400;

    public function __construct(
        private CacheInterface $siteSearchFoldsCache,
    ) {
    }

    /**
     * @param list<string> $texts
     * @return list<string> the fold of each text, in the same order
     */
    public function foldAll(string $kind, array $texts): array
    {
        $fold = static fn (): array => array_map(SearchText::fold(...), $texts);

        if ($texts === []) {
            return [];
        }

        try {
            $folds = $this->siteSearchFoldsCache->get(
                $kind . '_v' . SearchText::VERSION . '_' . hash('xxh128', implode("\n", $texts)),
                static function (ItemInterface $item) use ($fold): array {
                    $item->expiresAfter(self::TTL_SECONDS);

                    return $fold();
                },
            );
        } catch (Throwable) {
            return $fold();
        }

        return count($folds) === count($texts) ? $folds : $fold();
    }
}
