<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\OwnFieldFilter;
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

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function of(string $name): null|KeptRows
    {
        $header = $this->requestStack->getMainRequest()?->headers->get(self::HEADER) ?? '';

        if ($header === '' || strlen($header) > self::LONGEST) {
            return null;
        }

        $lists = json_decode(rawurldecode($header), true);

        foreach (is_array($lists) ? $lists : [] as $list) {
            if (
                is_array($list)
                && ($list['of'] ?? null) === $name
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
                );
            }
        }

        return null;
    }
}
