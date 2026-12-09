<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Query\GetCommunityPulse;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The desktop right rail of Home's feed (≥ 1200 px): today's numbers of the community. Counts only - the same for every
 * viewer, so one 5-minute cache entry serves everybody (no names, nothing a block or a private profile changes).
 */
readonly final class HomeFeedRail
{
    private const int TTL_SECONDS = 300;

    public function __construct(
        private GetCommunityPulse $getCommunityPulse,
        private CacheInterface $cache,
    ) {
    }

    /**
     * @return array{solved: int, puzzlers: int, pieces: int}
     */
    public function today(): array
    {
        /** @var array{solved: int, puzzlers: int, pieces: int} */
        return $this->cache->get('home_feed_rail_today_v1', function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL_SECONDS);
            $pulse = $this->getCommunityPulse->lastDay();

            return ['solved' => $pulse->solved, 'puzzlers' => $pulse->puzzlers, 'pieces' => $pulse->pieces];
        });
    }
}
