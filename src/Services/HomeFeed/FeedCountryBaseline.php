<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Query\GetCommunityScopeStats;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Which countries are rarely seen in the feed (under one finish a day over 30 days: "a rarely seen country", FeedScore
 * V) and which are big (a tenth of all finishes or more: "your country" counts less there) - docs/features/home-feed/ranking.md.
 * From community_scope_stats (the 15-minute community cron; it counts imports too, close enough for a flag), the same
 * for everybody, an hour in Redis.
 */
readonly final class FeedCountryBaseline
{
    private const string KEY = 'home_feed_country_baseline_v1';
    private const int TTL_SECONDS = 3600;

    public function __construct(
        private GetCommunityScopeStats $getCommunityScopeStats,
        private CacheInterface $homeFeedBaselineCache,
    ) {
    }

    /**
     * @return array{rare: array<string, true>, big: array<string, true>} lowercase country codes
     */
    public function get(): array
    {
        /** @var array{rare: array<string, true>, big: array<string, true>} $baseline */
        $baseline = $this->homeFeedBaselineCache->get(self::KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL_SECONDS);
            $solves = [];

            foreach ($this->getCommunityScopeStats->countries() as $statistics) {
                $country = $statistics->country();

                if ($country !== null) {
                    $solves[strtolower($country->name)] = $statistics->solves30d;
                }
            }

            $total = array_sum($solves);
            $rare = [];
            $big = [];

            foreach ($solves as $country => $count) {
                if ($count < 30) {
                    $rare[$country] = true;
                }

                if ($total > 0 && $count / $total >= 0.1) {
                    $big[$country] = true;
                }
            }

            return ['rare' => $rare, 'big' => $big];
        });

        return $baseline;
    }
}
