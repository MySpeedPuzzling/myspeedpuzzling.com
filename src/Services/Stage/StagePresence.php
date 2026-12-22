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
 * per host and page (`{playerId}|{device}`), written by one atomic call that also renews the hash's expiry - so two
 * hosts (or one host's two pages) beating at once never overwrite each other and a day's presence never runs out while
 * anybody beats. "Leave" writes a beat that says so.
 *
 * @phpstan-type HostPresence array{seenMs: int, camera: bool, screen: bool}
 */
final readonly class StagePresence
{
    public const int BEAT_MS = 10_000;
    // After this long without a beat the host counts as gone (§3: 30 s)
    public const int GONE_AFTER_MS = 30_000;
    private const string KEY_PREFIX = 'stage:';
    private const string DEVICE_SEPARATOR = '|';

    public function __construct(
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * `$device` = the page's own id (one per browser tab, kept across a reload): one field per player **and** page, so
     * one host on two devices - the laptop with the camera, the phone without - never overwrites one page's beat with
     * the other's (a speaker flapping at every beat, and every flap a signal to every phone). An old page sends none.
     */
    public function beat(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs, string $device = ''): void
    {
        $this->write($competitionId, $day, self::field($playerId, $device), ['camera' => $camera, 'screen' => $screen, 'left' => false], $nowMs);
    }

    /**
     * The host closed the page ("Leave", the page going) - that page gone at once, not after GONE_AFTER_MS; the host's
     * other pages stay
     */
    public function left(string $competitionId, string $day, string $playerId, int $nowMs, string $device = ''): void
    {
        $this->write($competitionId, $day, self::field($playerId, $device), ['camera' => false, 'screen' => false, 'left' => true], $nowMs);
    }

    /**
     * Every host with a page that beat within GONE_AFTER_MS and did not leave, by player id: seen = their latest page's
     * beat, camera / screen = on any of their pages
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

        foreach ($beats as $field => $beat) {
            $seenMs = $beat['lastSeenMs'] ?? null;

            if (!is_int($seenMs) || $nowMs - $seenMs > self::GONE_AFTER_MS || ($beat['left'] ?? false) === true) {
                continue;
            }

            $playerId = explode(self::DEVICE_SEPARATOR, (string) $field, 2)[0];
            $before = $present[$playerId] ?? null;

            $present[$playerId] = [
                'seenMs' => max($seenMs, $before['seenMs'] ?? 0),
                'camera' => ($beat['camera'] ?? false) === true || ($before['camera'] ?? false),
                'screen' => ($beat['screen'] ?? false) === true || ($before['screen'] ?? false),
            ];
        }

        ksort($present);

        return $present;
    }

    private static function field(string $playerId, string $device): string
    {
        $playerId = strtolower($playerId);

        // A page's id is ours (crypto.randomUUID()); anything else is no device rather than a field of its choosing
        return preg_match('/^[a-z0-9-]{1,64}$/', $device) === 1 ? $playerId . self::DEVICE_SEPARATOR . $device : $playerId;
    }

    /**
     * @param array{camera: bool, screen: bool, left: bool} $data
     */
    private function write(string $competitionId, string $day, string $field, array $data, int $nowMs): void
    {
        try {
            $this->presence->beat(self::key($competitionId, $day), $field, $data, $nowMs);
        } catch (\Throwable $exception) {
            $this->logger->info('A stage page\'s beat could not be kept', ['exception' => $exception]);
        }
    }

    private static function key(string $competitionId, string $day): string
    {
        return self::KEY_PREFIX . strtolower($competitionId) . ':' . $day;
    }
}
