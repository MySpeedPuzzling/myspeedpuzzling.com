<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\RememberedPage;
use Symfony\Component\HttpFoundation\Request;

/**
 * "Remember my filters" (docs/design-system/filters.md) on a page whose address is its filters: Players, Records and the boards of Level,
 * Achievement Points and Karma. A visit without a filter in its address brings what the browser kept in a header (RequestedKeptRows);
 * the page then reads it as if the address had said it, so every rule for an address holds for it too.
 */
final readonly class RememberedPages
{
    /** list => the filters that are kept, as in assets/remembered_lists.js. Never what a page shows without being a filter: how many rows, the pieces */
    public const array FILTERS = [
        'players' => ['scope', 'active', 'events', 'swaps', 'instagram', 'sort', 'period', 'kind'],
        'records' => ['period', 'from', 'to', 'country', 'first_try', 'unboxed'],
        'level' => ['country', 'favorites', 'period'],
        'achievement-points' => ['country', 'favorites'],
        'karma' => ['kind', 'country', 'favorites', 'period'],
    ];

    public function __construct(
        private RequestedKeptRows $requestedKeptRows,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * The request as the page has to read it. A filter in the address wins
     */
    public function asked(Request $request, string $list): Request
    {
        $kept = $this->kept($list);

        if ($kept === null || $this->namesAFilter($request, $list)) {
            return $request;
        }

        parse_str($kept->chosen, $said);
        $filters = array_filter(array_intersect_key($said, array_flip(self::FILTERS[$list])), is_string(...));

        return $request->duplicate([...$request->query->all(), ...$filters]);
    }

    /**
     * @param Request $asked what asked() said of the request
     * @param array<string, null|string|int> $chosen the filters that are on once the page checked them, null = off
     * @param list<string> $places
     */
    public function page(Request $request, Request $asked, string $list, array $chosen, string $address, array $places): null|RememberedPage
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return null;
        }

        $kept = $this->kept($list);
        $said = http_build_query($chosen);
        // The apps bring a page up to date after a pause: its address has the kept filters by then
        $isFromLastTime = $kept !== null && $said !== '' && ($asked !== $request || $said === $kept->chosen);

        return new RememberedPage($player->playerId, $list, $said, $isFromLastTime, $address, $places);
    }

    private function kept(string $list): null|RememberedFilters
    {
        $kept = $this->requestedKeptRows->remembered($list);
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $kept !== null && $player !== null && $kept->isOf($player->playerId) ? $kept : null;
    }

    private function namesAFilter(Request $request, string $list): bool
    {
        return array_intersect_key($request->query->all(), array_flip(self::FILTERS[$list])) !== [];
    }
}
