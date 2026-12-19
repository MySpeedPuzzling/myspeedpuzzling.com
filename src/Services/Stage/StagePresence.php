<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;

/**
 * Which hosts have their stage page open, and with what (docs/features/online-competitions/venue-parts.md §3 "Rules and
 * edge cases": "The host on air closes the page: after 30 s without them the scene falls to the next host with a
 * camera"). Every stage page beats every BEAT_MS (`online_stage_act` `beat`): its camera on or not, its screen shared or
 * not. Telemetry, never Postgres: a lost beat is the next one.
 *
 * Kept in the online rounds' presence (OnlinePresence - redis-state in production): one hash per event day, one field
 * per host, written by one atomic call that also renews the hash's expiry - so two hosts beating at once never
 * overwrite each other and a day's presence never runs out while anybody beats. "Leave" writes a beat that says so.
 *
 * @phpstan-type HostPresence array{seenMs: int, camera: bool, screen: bool}
 */
final readonly class StagePresence
{
    public const int BEAT_MS = 10_000;
    // After this long without a beat the host counts as gone (§3: 30 s)
    public const int GONE_AFTER_MS = 30_000;
    private const string KEY_PREFIX = 'stage:';

    public function __construct(
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    public function beat(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs): void
    {
        $this->write($competitionId, $day, $playerId, ['camera' => $camera, 'screen' => $screen, 'left' => false], $nowMs);
    }

    /**
     * The host closed the page ("Leave", the page going) - gone at once, not after GONE_AFTER_MS
     */
    public function left(string $competitionId, string $day, string $playerId, int $nowMs): void
    {
        $this->write($competitionId, $day, $playerId, ['camera' => false, 'screen' => false, 'left' => true], $nowMs);
    }

    /**
     * Every host who beat within GONE_AFTER_MS and did not leave, by player id
     *
     * @return array<string, HostPresence> player id => presence
     */
    public function presentOn(string $competitionId, string $day, int $nowMs): array
    {
        $present = [];

        try {
            $beats = $this->presence->forRound(self::key($competitionId, $day));
        } catch (\Throwable $exception) {
            // Telemetry: unknown = nobody known to be there (the scene falls back, slides stay)
            $this->logger->info('The stage\'s hosts could not be read', ['exception' => $exception]);

            return [];
        }

        ksort($beats);

        foreach ($beats as $playerId => $beat) {
            $seenMs = $beat['lastSeenMs'] ?? null;

            if (!is_int($seenMs) || $nowMs - $seenMs > self::GONE_AFTER_MS || ($beat['left'] ?? false) === true) {
                continue;
            }

            $present[(string) $playerId] = [
                'seenMs' => $seenMs,
                'camera' => ($beat['camera'] ?? false) === true,
                'screen' => ($beat['screen'] ?? false) === true,
            ];
        }

        return $present;
    }

    /**
     * @param array{camera: bool, screen: bool, left: bool} $data
     */
    private function write(string $competitionId, string $day, string $playerId, array $data, int $nowMs): void
    {
        try {
            $this->presence->beat(self::key($competitionId, $day), strtolower($playerId), $data, $nowMs);
        } catch (\Throwable $exception) {
            $this->logger->info('A stage page\'s beat could not be kept', ['exception' => $exception]);
        }
    }

    private static function key(string $competitionId, string $day): string
    {
        return self::KEY_PREFIX . strtolower($competitionId) . ':' . $day;
    }
}
