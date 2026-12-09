<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Psr\Clock\ClockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The everyone layer of Home's feed (docs/features/home-feed/phase-2-feed.md "Read model", D-cache): a guest's page
 * (no viewer, default settings - nobody blocked, no allow list, no own rows) is the same for every guest, so its rows
 * are kept for 30 seconds, keyed by the statement, its parameters and the 30-second window `now` falls into. A signed-in
 * viewer's personal layer and the "↑ N new" count stay live. Off in .env.test (a test seeds rows and reads again).
 */
final readonly class HomeFeedGuestCache
{
    public const int TTL_SECONDS = 30;

    public function __construct(
        private CacheInterface $homeFeedGuestCache,
        private ClockInterface $clock,
        private bool $enabled = true,
    ) {
    }

    /**
     * The rows with their read mark (GetHomeFeedRows::pageRead()) - cached together, so the "↑ N new" count of a guest
     * served from the cache still counts every row written after those rows were read
     *
     * @param array<string, mixed> $parameters without the moving `now` / `notBefore`, which the window stands for
     * @param callable(): array{readMark: string, rows: list<array<string, mixed>>} $fetch
     * @return array{readMark: string, rows: list<array<string, mixed>>}
     */
    public function read(bool $cacheable, string $sql, array $parameters, callable $fetch): array
    {
        if ($cacheable === false || $this->enabled === false) {
            return $fetch();
        }

        $window = intdiv($this->clock->now()->getTimestamp(), self::TTL_SECONDS);
        $key = 'home_feed_' . md5($sql . '|' . serialize($parameters) . '|' . $window);

        /** @var array{readMark: string, rows: list<array<string, mixed>>} $read */
        $read = $this->homeFeedGuestCache->get($key, static function (ItemInterface $item) use ($fetch): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return $fetch();
        });

        return $read;
    }
}
