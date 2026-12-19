<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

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

    /** How many reads of devices were asked (one per call, whatever it asks for) - what a test counts round trips by */
    public int $deviceReads = 0;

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
        $this->deviceReads++;

        return $this->devices[strtolower($roundId)][strtolower($participantId)] ?? [];
    }

    public function lastSeenOfDevicesOfMany(string $roundId, array $participantIds): array
    {
        $this->deviceReads++;
        $lastSeen = [];

        foreach ($participantIds as $participantId) {
            $lastSeen[strtolower($participantId)] = $this->devices[strtolower($roundId)][strtolower($participantId)] ?? [];
        }

        return $lastSeen;
    }
}
