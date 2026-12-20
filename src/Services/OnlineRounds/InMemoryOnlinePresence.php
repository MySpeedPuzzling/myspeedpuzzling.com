<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Value\OnlineVideoConnection;

/**
 * Presence kept in the process - the test environment's OnlinePresence (config/services_test.php), and every
 * environment's until the redis-state implementation is bound.
 *
 * Deliberately not reset between requests of one kernel (like InMemoryApiUsageCounter): a test's heartbeat must be
 * visible to the control room request that follows it. It holds one beat per participant and round (and one of another
 * device), so a long-running worker keeps no more than the latest state of the rounds it saw.
 */
final class InMemoryOnlinePresence implements OnlinePresence
{
    /** @var array<string, array<string, array<string, mixed>>> round id => participant id => the holding device's last beat */
    private array $beats = [];

    /** @var array<string, array<string, array<string, mixed>>> round id => participant id => another device's last beat */
    private array $others = [];

    /** @var array<string, array<string, array<string, int>>> round id => participant id => device id => its last beat */
    private array $devices = [];

    /** @var array<string, array<string, array<string, array{sinceMs: int, lastMs: int, connection: null|string}>>> competition id => participant id => device id */
    private array $people = [];

    /** @var array<string, array{sinceMs: int, reportedAtMs: int}> "competition participant device" => of its connection */
    private array $connections = [];

    /** @var array<string, array{int, int}> "competition participant" => nobody of them was there between these two beats */
    private array $gaps = [];

    /** How many reads of people were asked (one per call, whatever it asks for) - what a test counts round trips by */
    public int $peopleReads = 0;

    public function beat(string $roundId, string $participantId, array $data, int $nowMs, bool $holdsEntry = true): void
    {
        $beat = [...$data, 'lastSeenMs' => $nowMs];

        if ($holdsEntry) {
            $this->beats[strtolower($roundId)][strtolower($participantId)] = $beat;
        } else {
            $this->others[strtolower($roundId)][strtolower($participantId)] = $beat;
        }

        $deviceId = $data['deviceId'] ?? null;

        if (is_string($deviceId)) {
            $devices = [...($this->devices[strtolower($roundId)][strtolower($participantId)] ?? []), $deviceId => $nowMs];
            arsort($devices);
            $this->devices[strtolower($roundId)][strtolower($participantId)] = array_slice($devices, 0, self::MAX_DEVICES, true);
        }
    }

    public function forRound(string $roundId): array
    {
        return OnlinePresenceRecords::of($this->beats[strtolower($roundId)] ?? [], $this->others[strtolower($roundId)] ?? []);
    }

    public function lastSeenOfDevices(string $roundId, string $participantId): array
    {
        return $this->devices[strtolower($roundId)][strtolower($participantId)] ?? [];
    }

    public function seen(string $competitionId, string $participantId, string $deviceId, int $nowMs, null|OnlineVideoConnection $connection = null): void
    {
        $devices = $this->people[strtolower($competitionId)][strtolower($participantId)] ?? [];
        $before = $devices[$deviceId] ?? null;
        $lastMs = $devices === [] ? null : max(array_column($devices, 'lastMs'));

        if ($lastMs !== null && $nowMs - $lastMs > self::GONE_AFTER_MS) {
            $this->gaps[strtolower($competitionId . ' ' . $participantId)] = [$lastMs, $nowMs];
        }

        $devices[$deviceId] = [
            'sinceMs' => $before !== null && $nowMs - $before['lastMs'] <= self::GONE_AFTER_MS ? $before['sinceMs'] : $nowMs,
            'lastMs' => $nowMs,
            'connection' => $before['connection'] ?? null,
        ];
        $key = strtolower($competitionId . ' ' . $participantId) . ' ' . $deviceId;
        $known = $devices[$deviceId]['connection'] === null ? null : ($this->connections[$key] ?? null);

        if (
            $connection !== null
            && ($known === null
                || $devices[$deviceId]['connection'] === $connection->id
                || min($connection->sinceMs, $nowMs) >= $known['sinceMs']
                || $nowMs - $known['reportedAtMs'] > self::GONE_AFTER_MS)
        ) {
            $devices[$deviceId]['connection'] = $connection->id;
            $this->connections[$key] = ['sinceMs' => min($connection->sinceMs, $nowMs), 'reportedAtMs' => $nowMs];
        }

        uasort($devices, static fn (array $a, array $b): int => $b['lastMs'] <=> $a['lastMs']);
        $this->people[strtolower($competitionId)][strtolower($participantId)] = array_slice($devices, 0, self::MAX_DEVICES, true);
    }

    public function devicesOfPeople(string $competitionId, array $participantIds): array
    {
        $this->peopleReads++;

        return array_intersect_key($this->people[strtolower($competitionId)] ?? [], array_flip(array_map(strtolower(...), $participantIds)));
    }

    public function lastSeenOfPeople(string $competitionId, array $participantIds): array
    {
        $seen = [];

        foreach ($this->devicesOfPeople($competitionId, $participantIds) as $participantId => $devices) {
            $seen[$participantId] = [
                'lastMs' => max([0, ...array_column($devices, 'lastMs')]),
                'gap' => $this->gaps[strtolower($competitionId . ' ' . $participantId)] ?? null,
            ];
        }

        return $seen;
    }
}
