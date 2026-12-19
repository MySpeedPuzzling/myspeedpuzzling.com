<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Which hosts have their stage page open, and with what (docs/features/online-competitions/venue-parts.md §3 "Rules and
 * edge cases": "The host on air closes the page: after 30 s without them the scene falls to the next host with a
 * camera"). Every stage page beats every BEAT_MS (`online_stage_beat`): its camera on or not, its screen shared or not.
 * Kept in the shared cache (Redis in production), never in Postgres - it is telemetry: a lost beat is the next one.
 *
 * Per event day: one item per host and an index of the hosts who beat (TTL_SECONDS - a host gone longer is forgotten).
 *
 * @phpstan-type HostPresence array{seenMs: int, camera: bool, screen: bool}
 */
final readonly class StagePresence
{
    public const int BEAT_MS = 10_000;
    // After this long without a beat the host counts as gone (§3: 30 s)
    public const int GONE_AFTER_MS = 30_000;
    public const int TTL_SECONDS = 600;
    private const string PREFIX = 'online_stage_presence.v1.';

    public function __construct(
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    public function beat(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs): void
    {
        $playerId = strtolower($playerId);

        try {
            $hostKey = self::key($competitionId, $day) . '.' . $playerId;
            $this->cache->delete($hostKey);
            $this->cache->get($hostKey, static function (ItemInterface $item) use ($nowMs, $camera, $screen): array {
                $item->expiresAfter(self::TTL_SECONDS);

                return ['seenMs' => $nowMs, 'camera' => $camera, 'screen' => $screen];
            });

            $hosts = $this->hostsOf($competitionId, $day);

            if (!in_array($playerId, $hosts, true)) {
                $indexKey = self::key($competitionId, $day);
                $this->cache->delete($indexKey);
                $this->cache->get($indexKey, static function (ItemInterface $item) use ($hosts, $playerId): array {
                    $item->expiresAfter(self::TTL_SECONDS);

                    return [...$hosts, $playerId];
                });
            }
        } catch (\Throwable $exception) {
            $this->logger->info('A stage page\'s beat could not be kept', ['exception' => $exception]);
        }
    }

    /**
     * The host closed the page ("Leave", the page going) - gone at once, not after GONE_AFTER_MS
     */
    public function left(string $competitionId, string $day, string $playerId): void
    {
        try {
            $this->cache->delete(self::key($competitionId, $day) . '.' . strtolower($playerId));
        } catch (\Throwable $exception) {
            $this->logger->info('A stage page\'s leave could not be kept', ['exception' => $exception]);
        }
    }

    /**
     * Every host who beat within GONE_AFTER_MS, the earliest in the index first
     *
     * @return array<string, HostPresence> player id => presence
     */
    public function presentOn(string $competitionId, string $day, int $nowMs): array
    {
        $present = [];

        try {
            foreach ($this->hostsOf($competitionId, $day) as $playerId) {
                /** @var mixed $presence */
                $presence = $this->cache->get(self::key($competitionId, $day) . '.' . $playerId, static function (ItemInterface $item, bool &$save): null {
                    $save = false;

                    return null;
                });

                if (is_array($presence) && is_int($presence['seenMs'] ?? null) && $nowMs - $presence['seenMs'] <= self::GONE_AFTER_MS) {
                    $present[$playerId] = [
                        'seenMs' => $presence['seenMs'],
                        'camera' => ($presence['camera'] ?? false) === true,
                        'screen' => ($presence['screen'] ?? false) === true,
                    ];
                }
            }
        } catch (\Throwable $exception) {
            // Telemetry: unknown = nobody known to be there (the scene falls back, slides stay)
            $this->logger->info('The stage\'s hosts could not be read', ['exception' => $exception]);
        }

        return $present;
    }

    /**
     * @return list<string>
     */
    private function hostsOf(string $competitionId, string $day): array
    {
        /** @var mixed $hosts */
        $hosts = $this->cache->get(self::key($competitionId, $day), static function (ItemInterface $item, bool &$save): array {
            $save = false;

            return [];
        });

        return is_array($hosts) ? array_values(array_filter($hosts, 'is_string')) : [];
    }

    private static function key(string $competitionId, string $day): string
    {
        return self::PREFIX . strtolower($competitionId) . '.' . $day;
    }
}
