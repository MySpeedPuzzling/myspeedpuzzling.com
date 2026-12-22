<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;

/**
 * Which hosts have their stage page open, and with what (docs/features/online-competitions/venue-parts.md §3 "Rules and
 * edge cases": "The host on air closes the page: after 30 s without them the scene falls to the next host with a
 * camera"; "As built: the host stays on air"). Every stage page beats every BEAT_MS (`online_stage_act` `beat`): its
 * camera on or not, its microphone on the stage or not, its screen shared or not. Telemetry, never Postgres: a lost beat
 * is the next one.
 *
 * - **Away** (`away`): the page of a host on air went without the host asking for it - a reload, a deploy's full load,
 *   the app started again, Android's page process gone, a link the page could not hold. The host stays what they were
 *   for AWAY_GRACE_MS, so no phone falls to "We'll be right back" while they come back with one tap.
 * - **Left** (`left`): the host asked to go - "Leave", "Leave" in the page's question before a link. Gone at once.
 *
 * Kept in the online rounds' presence (OnlinePresence - redis-state in production): one hash per event day, one field
 * per host, written by one atomic call that also renews the hash's expiry - so two hosts beating at once never
 * overwrite each other and a day's presence never runs out while anybody beats.
 *
 * @phpstan-type HostPresence array{seenMs: int, camera: bool, microphone: bool, screen: bool, away: bool, goneAtMs: int}
 */
final readonly class StagePresence
{
    public const int BEAT_MS = 10_000;
    // After this long without a beat the host counts as gone (§3: 30 s)
    public const int GONE_AFTER_MS = 30_000;
    /**
     * How long a host whose page went away keeps their place. Measured in the walk of 2026-12-22 (a computer, the site
     * local, RealtimeKit real): the reloaded page offers "Go back on air" 0.7 s after the reload, the camera is back on
     * a puzzler's phone 5.6 s after it with a tap one second after the button - the phone saw the host's initials and
     * "Back in a moment" from 2.4 s, never "We'll be right back". A phone on mobile data, a slower tap or an app's cold
     * start take seconds more (a real-phone walk is open). 25 s covers that several times over; longer would
     * leave 150 people looking at the host's initials when the host really closed the page - and it stays under
     * GONE_AFTER_MS, the time a page that dies without a word (no `pagehide` at all) holds its place.
     */
    public const int AWAY_GRACE_MS = 25_000;
    private const string KEY_PREFIX = 'stage:';

    public function __construct(
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * `$tab`: the page's own random id (one per page load - a duplicated tab or the old tab of a reload has another). The
     * last beating page's is kept: only that page's `away` / `left` counts (tabCounts())
     */
    public function beat(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs, bool $microphone = false, null|string $tab = null): void
    {
        $this->write($competitionId, $day, $playerId, ['camera' => $camera, 'microphone' => $microphone, 'screen' => $screen, 'left' => false, 'away' => false, 'tab' => $tab], $nowMs);
    }

    /**
     * The host's page went on its own (a reload, a crash, the app started again) - kept as they were for AWAY_GRACE_MS.
     * Not from the page that beats now: the old page's keepalive arriving after the reloaded page's first beat changes
     * nothing (false)
     */
    public function away(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs, bool $microphone = false, null|string $tab = null): bool
    {
        if (!$this->tabCounts($competitionId, $day, $playerId, $tab)) {
            return false;
        }

        $this->write($competitionId, $day, $playerId, ['camera' => $camera, 'microphone' => $microphone, 'screen' => $screen, 'left' => false, 'away' => true, 'tab' => $tab], $nowMs);

        return true;
    }

    /**
     * The host asked to go ("Leave") - gone at once, not after GONE_AFTER_MS. A second tab of the host closing never
     * takes the one that beats now off the stage (false)
     */
    public function left(string $competitionId, string $day, string $playerId, int $nowMs, null|string $tab = null): bool
    {
        if (!$this->tabCounts($competitionId, $day, $playerId, $tab)) {
            return false;
        }

        $this->write($competitionId, $day, $playerId, ['camera' => false, 'microphone' => false, 'screen' => false, 'left' => true, 'away' => false, 'tab' => $tab], $nowMs);

        return true;
    }

    /**
     * The page saying it went is the page that beats now - or one of them says nothing of its tab (a page of the release
     * before, nothing stored yet). Read, then written: two pages of one host racing within a few milliseconds is the
     * one case left to the next beat (telemetry, ≤ BEAT_MS)
     */
    private function tabCounts(string $competitionId, string $day, string $playerId, null|string $tab): bool
    {
        if ($tab === null) {
            return true;
        }

        try {
            $stored = $this->presence->forRound(self::key($competitionId, $day))[strtolower($playerId)]['tab'] ?? null;
        } catch (\Throwable $exception) {
            $this->logger->info('The stage\'s hosts could not be read', ['exception' => $exception]);

            return true;
        }

        return !is_string($stored) || $stored === $tab;
    }

    /**
     * Every host who beat within GONE_AFTER_MS (an away one within AWAY_GRACE_MS of going) and did not leave, by player id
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

            if (!is_int($seenMs) || ($beat['left'] ?? false) === true) {
                continue;
            }

            $away = ($beat['away'] ?? false) === true;
            $goneAtMs = $seenMs + ($away ? self::AWAY_GRACE_MS : self::GONE_AFTER_MS);

            if ($nowMs > $goneAtMs) {
                continue;
            }

            $present[(string) $playerId] = [
                'seenMs' => $seenMs,
                'camera' => ($beat['camera'] ?? false) === true,
                // Pages of the release before say nothing of it: as before, only their camera puts them on the stage
                'microphone' => ($beat['microphone'] ?? false) === true,
                'screen' => ($beat['screen'] ?? false) === true,
                'away' => $away,
                'goneAtMs' => $goneAtMs,
            ];
        }

        return $present;
    }

    /**
     * @param array{camera: bool, microphone: bool, screen: bool, left: bool, away: bool, tab: null|string} $data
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
