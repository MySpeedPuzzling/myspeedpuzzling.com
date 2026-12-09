<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use Redis;
use RuntimeException;

/**
 * The feed counters in the `redis-state` instance (noeviction + AOF, the API usage counters' connection): one hash per
 * UTC day, `feed_stats:{Ymd}` "platform|chip|metric" => count, HINCRBY in one pipeline per request, kept 3 days after
 * the last write. Stateless between requests (FrankenPHP worker mode) apart from the lazy connection.
 */
final readonly class RedisFeedStatsCounter implements FeedStatsCounter
{
    public const int DAY_TTL_SECONDS = 3 * 86400;

    public function __construct(
        private Redis $redis,
        private string $keyPrefix = 'feed_stats:',
    ) {
    }

    public function add(DateTimeImmutable $day, array $increments): void
    {
        if ($increments === []) {
            return;
        }

        $key = $this->key($day);
        $pipeline = $this->redis->multi(Redis::PIPELINE);

        foreach ($increments as $field => $count) {
            $pipeline->hIncrBy($key, $field, $count);
        }

        $pipeline->expire($key, self::DAY_TTL_SECONDS);

        if ($pipeline->exec() === false) {
            throw new RuntimeException('Recording feed statistics failed: ' . ($this->redis->getLastError() ?? 'unknown Redis error'));
        }
    }

    public function totals(DateTimeImmutable $day): array
    {
        $hash = $this->redis->hGetAll($this->key($day));

        if (!is_array($hash)) {
            throw new RuntimeException('Reading feed statistics failed: ' . ($this->redis->getLastError() ?? 'unknown Redis error'));
        }

        $totals = [];

        foreach ($hash as $field => $value) {
            if (is_numeric($value)) {
                $totals[(string) $field] = (int) $value;
            }
        }

        return $totals;
    }

    private function key(DateTimeImmutable $day): string
    {
        return $this->keyPrefix . $day->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
    }
}
