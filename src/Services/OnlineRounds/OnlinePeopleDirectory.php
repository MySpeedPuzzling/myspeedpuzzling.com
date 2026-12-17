<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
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
    // v2: the rows carry their rounds - never read a row of the release before
    public const string KEY_PREFIX = 'online_people.v2.';
    public const string GENERATION_KEY_PREFIX = 'online_people_generation.';
    public const int TTL_SECONDS = 3;
    // Outlives every answer stored before it
    public const int GENERATION_TTL_SECONDS = 60;

    public function __construct(
        private CacheInterface $cache,
        private GetOnlinePeople $getOnlinePeople,
    ) {
    }

    /**
     * @return OnlineDirectory
     */
    public function of(string $competitionId): array
    {
        $key = self::KEY_PREFIX . strtolower($competitionId);
        $generation = $this->generation($competitionId);
        $compute = function (ItemInterface $item) use ($competitionId, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return ['generation' => $generation, 'directory' => $this->getOnlinePeople->directory($competitionId)];
        };

        /** @var array{generation: null|string, directory: OnlineDirectory} $cached */
        $cached = $this->cache->get($key, $compute);

        if ($cached['generation'] !== $generation) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, directory: OnlineDirectory} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached['directory'];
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
