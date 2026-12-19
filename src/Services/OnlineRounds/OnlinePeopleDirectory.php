<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * An event's people as the database has them (GetOnlinePeople::directory()), kept for TTL_SECONDS in the shared cache:
 * 150 pages reading at once when somebody joins cost two statements. Raw - only OnlinePeople may read it, it decides
 * what a viewer sees at every read.
 *
 * forget() is called once a change is committed (a new number in a video room, SignalOnlinePeopleChanged), before
 * anybody is told to read again. It also starts a new generation (the OnlineAccessLight pattern): a read that asked the
 * database before the commit and stores its answer after the forget is not believed - without it, a page that reads once
 * after the signal could keep a blocked or private player for good.
 *
 * @phpstan-import-type OnlineDirectory from GetOnlinePeople
 */
final readonly class OnlinePeopleDirectory
{
    // v3: the rows carry their rounds, the answer when it was built - never read a row of the release before
    public const string KEY_PREFIX = 'online_people.v3.';
    public const string GENERATION_KEY_PREFIX = 'online_people_generation.';
    public const int TTL_SECONDS = 3;
    // Outlives every answer stored before it
    public const int GENERATION_TTL_SECONDS = 60;

    public function __construct(
        private CacheInterface $cache,
        private GetOnlinePeople $getOnlinePeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return OnlineDirectory
     */
    public function of(string $competitionId): array
    {
        return $this->cached($competitionId)['directory'];
    }

    /**
     * When what of() gives was read from the database (epoch ms, at the latest) - at most TTL_SECONDS ago
     */
    public function builtAtMs(string $competitionId): int
    {
        return $this->cached($competitionId)['builtAtMs'];
    }

    /**
     * @return array{generation: null|string, builtAtMs: int, directory: OnlineDirectory}
     */
    private function cached(string $competitionId): array
    {
        $key = self::KEY_PREFIX . strtolower($competitionId);
        $generation = $this->generation($competitionId);
        $compute = function (ItemInterface $item) use ($competitionId, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            // Before the database is read: never newer than it says
            $builtAtMs = RoundClock::milliseconds($this->clock->now());

            return ['generation' => $generation, 'builtAtMs' => $builtAtMs, 'directory' => $this->getOnlinePeople->directory($competitionId)];
        };

        /** @var array{generation: null|string, builtAtMs: int, directory: OnlineDirectory} $cached */
        $cached = $this->cache->get($key, $compute);

        // ... or kept longer than it says: the cache rounds a lifetime up by as much as a second
        if (
            $cached['generation'] !== $generation
            || RoundClock::milliseconds($this->clock->now()) - $cached['builtAtMs'] > self::TTL_SECONDS * 1000
        ) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, builtAtMs: int, directory: OnlineDirectory} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached;
    }

    public function forget(string $competitionId): void
    {
        $generationKey = self::GENERATION_KEY_PREFIX . strtolower($competitionId);
        $generation = Uuid::uuid7()->toString();

        $this->cache->delete($generationKey);
        $this->cache->get($generationKey, static function (ItemInterface $item) use ($generation): string {
            $item->expiresAfter(self::GENERATION_TTL_SECONDS);

            return $generation;
        });
        $this->cache->delete(self::KEY_PREFIX . strtolower($competitionId));
    }

    /**
     * Null when nothing was forgotten lately - a look only, nothing is stored on a miss
     */
    private function generation(string $competitionId): null|string
    {
        /** @var mixed $generation */
        $generation = $this->cache->get(
            self::GENERATION_KEY_PREFIX . strtolower($competitionId),
            static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            },
        );

        return is_string($generation) ? $generation : null;
    }
}
