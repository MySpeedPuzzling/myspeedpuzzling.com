<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Cache\CacheItemPoolInterface;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A RealtimeKit call that failed a moment ago is not made again at once (docs/features/online-competitions/venue.md
 * §2.6): a hall of phones asking for their keys would otherwise hold a PHP worker each for the API's whole timeout.
 * The requests of the next SECONDS are refused without a call (`video_unreachable` 503) - the pages ask again by
 * themselves. `$what` is what failed: ANY for an API that does not answer at all, else one room.
 */
final readonly class RealtimeKitPause
{
    public const int SECONDS = 5;
    public const string ANY = 'api';

    public function __construct(
        #[Autowire(service: 'live_video_pause')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function check(string $operation, string $what): void
    {
        if ($this->cache->getItem(self::key($what))->isHit()) {
            throw RealtimeKitRequestFailed::paused($operation);
        }
    }

    public function start(string $what): void
    {
        $item = $this->cache->getItem(self::key($what));
        $item->set(true);
        $item->expiresAfter(self::SECONDS);
        $this->cache->save($item);
    }

    private static function key(string $what): string
    {
        return 'live_video_pause_' . hash('xxh128', $what);
    }
}
