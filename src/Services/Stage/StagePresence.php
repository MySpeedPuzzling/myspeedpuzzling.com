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
 * per host and page (`{playerId}|{device}`), written by one atomic call that also renews the hash's expiry - so two
 * hosts (or one host's two pages) beating at once never overwrite each other and a day's presence never runs out while
 * anybody beats.
 *
 * @phpstan-type HostPresence array{seenMs: int, camera: bool, microphone: bool, muted: null|bool, screen: bool, away: bool, goneAtMs: int}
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
    private const string DEVICE_SEPARATOR = '|';

    public function __construct(
        private OnlinePresence $presence,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * `$tab`: the page's own random id (one per page load - a duplicated tab or the old tab of a reload has another). The
     * last beating page's is kept: only that page's `away` / `left` counts (tabCounts()).
     *
     * `$device` = the page's own id (one per browser tab, kept across a reload): one field per player **and** page, so
     * one host on two devices - the laptop with the camera, the phone without - never overwrites one page's beat with
     * the other's (a speaker flapping at every beat, and every flap a signal to every phone). An old page sends none.
     *
     * `$muted` = the host muted themselves (their microphone stays on the stage): for the hosts' own sign "Live, but muted"
     * (StageHostView `me.sign`) alone, never in an answer to a participant. Null = the page does not say.
     */
    public function beat(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs, bool $microphone = false, null|string $tab = null, string $device = '', null|bool $muted = null): void
    {
        $this->write($competitionId, $day, self::field($playerId, $device), ['camera' => $camera, 'microphone' => $microphone, 'muted' => $muted, 'screen' => $screen, 'left' => false, 'away' => false, 'tab' => $tab], $nowMs);
    }

    /**
     * The host's page went on its own (a reload, a crash, the app started again) - kept as they were for AWAY_GRACE_MS.
     * Not from the page that beats now: the old page's keepalive arriving after the reloaded page's first beat changes
     * nothing (false)
     */
    public function away(string $competitionId, string $day, string $playerId, bool $camera, bool $screen, int $nowMs, bool $microphone = false, null|string $tab = null, string $device = ''): bool
    {
        $field = self::field($playerId, $device);

        if (!$this->tabCounts($competitionId, $day, $field, $tab)) {
            return false;
        }

        $this->write($competitionId, $day, $field, ['camera' => $camera, 'microphone' => $microphone, 'screen' => $screen, 'left' => false, 'away' => true, 'tab' => $tab], $nowMs);

        return true;
    }

    /**
     * The host asked to go ("Leave") - that page gone at once, not after GONE_AFTER_MS; the host's other pages stay. A
     * second tab of the host closing never takes the one that beats now off the stage (false)
     */
    public function left(string $competitionId, string $day, string $playerId, int $nowMs, null|string $tab = null, string $device = ''): bool
    {
        $field = self::field($playerId, $device);

        if (!$this->tabCounts($competitionId, $day, $field, $tab)) {
            return false;
        }

        $this->write($competitionId, $day, $field, ['camera' => false, 'microphone' => false, 'screen' => false, 'left' => true, 'away' => false, 'tab' => $tab], $nowMs);

        return true;
    }

    /**
     * The page saying it went is the page that beats now - or one of them says nothing of its tab (a page of the release
     * before, nothing stored yet). Read, then written: two pages of one host racing within a few milliseconds is the
     * one case left to the next beat (telemetry, ≤ BEAT_MS)
     */
    private function tabCounts(string $competitionId, string $day, string $field, null|string $tab): bool
    {
        if ($tab === null) {
            return true;
        }

        try {
            $stored = $this->presence->forRound(self::key($competitionId, $day))[$field]['tab'] ?? null;
        } catch (\Throwable $exception) {
            $this->logger->info('The stage\'s hosts could not be read', ['exception' => $exception]);

            return true;
        }

        return !is_string($stored) || $stored === $tab;
    }

    /**
     * Every host with a page that beat within GONE_AFTER_MS (an away one within AWAY_GRACE_MS of going) and did not
     * leave, by player id: seen / gone = their latest page's, camera / microphone / screen = on any of their pages, away
     * = every page of theirs still there is away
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

            if (!is_int($seenMs) || ($beat['left'] ?? false) === true) {
                continue;
            }

            $away = ($beat['away'] ?? false) === true;
            $goneAtMs = $seenMs + ($away ? self::AWAY_GRACE_MS : self::GONE_AFTER_MS);

            if ($nowMs > $goneAtMs) {
                continue;
            }

            $playerId = explode(self::DEVICE_SEPARATOR, (string) $field, 2)[0];
            $before = $present[$playerId] ?? null;

            $present[$playerId] = [
                'seenMs' => max($seenMs, $before['seenMs'] ?? 0),
                'camera' => ($beat['camera'] ?? false) === true || ($before['camera'] ?? false),
                // Pages of the release before say nothing of it: as before, only their camera puts them on the stage
                'microphone' => ($beat['microphone'] ?? false) === true || ($before['microphone'] ?? false),
                'muted' => self::mutedTogether($beat, $before),
                'screen' => ($beat['screen'] ?? false) === true || ($before['screen'] ?? false),
                'away' => $away && ($before['away'] ?? true),
                'goneAtMs' => max($goneAtMs, $before['goneAtMs'] ?? 0),
            ];
        }

        ksort($present);

        return $present;
    }

    /**
     * Whether the host's own microphone is off, over all their pages: one open microphone is enough to be heard. A page
     * that went (away) sends nothing: it only counts while no other page of the host is there. Null = no microphone there,
     * or a page of the release before, which does not say it
     *
     * @param array<string, mixed> $beat
     * @param null|HostPresence $before
     */
    private static function mutedTogether(array $beat, null|array $before): null|bool
    {
        $muted = ($beat['microphone'] ?? false) === true && is_bool($beat['muted'] ?? null) ? $beat['muted'] : null;

        $away = ($beat['away'] ?? false) === true;

        if ($before !== null && $before['away'] !== $away) {
            return $before['away'] ? $muted : $before['muted'];
        }

        if ($before === null || $before['microphone'] === false) {
            return $muted;
        }

        if (($beat['microphone'] ?? false) !== true) {
            return $before['muted'];
        }

        return $muted === false || $before['muted'] === false ? false : ($muted === null || $before['muted'] === null ? null : true);
    }

    private static function field(string $playerId, string $device): string
    {
        $playerId = strtolower($playerId);

        // A page's id is ours (crypto.randomUUID()); anything else is no device rather than a field of its choosing
        return preg_match('/^[a-z0-9-]{1,64}$/', $device) === 1 ? $playerId . self::DEVICE_SEPARATOR . $device : $playerId;
    }

    /**
     * @param array{camera: bool, microphone: bool, muted?: null|bool, screen: bool, left: bool, away: bool, tab: null|string} $data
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
