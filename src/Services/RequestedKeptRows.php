<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\OwnFieldFilter;
use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\RememberedFiltersCookie;
use SpeedPuzzling\Web\Value\RowsAroundPlace;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Back asks for a page with as many rows as were shown when it was left, so the first answer has the old place in it
 * (assets/kept_rows.js). In a header of that one request: never in an address, so nobody shares it and no search engine
 * sees it; AnonymousCacheHeadersSubscriber keeps such an answer out of the shared cache. It may name private filters and
 * what was searched for: the server's access log has no such header, Sentry gets it withheld (AuthorizationHeaderSentryScrubber).
 */
final readonly class RequestedKeptRows
{
    public const string HEADER = 'X-Kept-Rows';

    private const int LONGEST = 4000;
    private const string AROUND_PLACE = 'collection-place';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Back into a big collection: its script knows the whole list a moment later, these rows are there at once
     */
    public function aroundPlace(): null|RowsAroundPlace
    {
        foreach ($this->lists() as $list) {
            if (($list['of'] ?? null) === self::AROUND_PLACE) {
                return RowsAroundPlace::tryFrom($list['ids'] ?? null, $list['boxes'] ?? '');
            }
        }

        return null;
    }

    /**
     * What was searched for on a page whose search never stands in an address ("Only a puzzle"), null when Back does not ask
     */
    public function searchOf(string $name): null|string
    {
        foreach ($this->lists() as $list) {
            if (($list['of'] ?? null) === $name && is_string($list['search'] ?? null)) {
                return $list['search'];
            }
        }

        return null;
    }

    public function of(string $name): null|KeptRows
    {
        foreach ($this->lists() as $list) {
            if (
                ($list['of'] ?? null) === $name
                && is_string($list['list'] ?? null)
                && is_int($list['rows'] ?? null)
                && is_int($list['above'] ?? 0)
                && is_int($list['below'] ?? 0)
            ) {
                $collection = $list['collection'] ?? null;

                return KeptRows::capped(
                    $list['list'],
                    $list['rows'],
                    $list['above'] ?? 0,
                    $list['below'] ?? 0,
                    is_string($collection) ? $collection : null,
                    OwnFieldFilter::fromUserInput($list['own'] ?? null)->specs(),
                    ($list['asLastTime'] ?? null) === true,
                );
            }
        }

        return null;
    }

    /**
     * "Remember my filters" on a list the server filters: a visit inside the site brings what the browser kept (assets/remembered_lists.js),
     * a page the browser loads itself has it in a cookie
     */
    public function remembered(string $name): null|RememberedFilters
    {
        foreach ($this->lists() as $list) {
            if (($list['of'] ?? null) === $name && isset($list['opens'])) {
                return RememberedFilters::fromInput($list['opens']);
            }
        }

        $request = $this->requestStack->getMainRequest();

        return $request === null ? null : RememberedFiltersCookie::read($request, $name);
    }

    /**
     * @return list<array<mixed>>
     */
    private function lists(): array
    {
        $header = $this->requestStack->getMainRequest()?->headers->get(self::HEADER) ?? '';

        if ($header === '' || strlen($header) > self::LONGEST) {
            return [];
        }

        $lists = json_decode(rawurldecode($header), true);

        return array_values(array_filter(is_array($lists) ? $lists : [], is_array(...)));
    }
}
