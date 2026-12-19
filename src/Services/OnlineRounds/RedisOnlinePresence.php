<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Redis;
use RuntimeException;

/**
 * Presence in the `redis-state` instance (docs/features/online-competitions/README.md §5.6): one hash per round,
 * `{prefix}{roundId}`, field = the participant id, value = the last heartbeat of the device holding their entry as JSON
 * with `lastSeenMs`; another device's beat goes to the field `{participantId}#other` (OTHER_DEVICE_SUFFIX), never over
 * the holder's; `{participantId}#devices` (DEVICES_SUFFIX) holds when each of the entry's last few devices beat
 * (`{deviceId: ms}`, at most MAX_DEVICES - bounded whatever sends). One Lua call per heartbeat (HSET + EXPIRE, one atomic round trip) - Postgres never sees a heartbeat.
 *
 * Every beat renews the hash's TTL_SECONDS: redis-state is capped at 64 MB with noeviction, so nothing may live there
 * without an expiry - a round's presence goes six hours after its last heartbeat. Stateless between requests apart from
 * the shared connection (FrankenPHP worker mode), like RedisApiUsageCounter.
 */
final readonly class RedisOnlinePresence implements OnlinePresence
{
    public const int TTL_SECONDS = 6 * 3600;
    public const string OTHER_DEVICE_SUFFIX = '#other';
    public const string DEVICES_SUFFIX = '#devices';

    private const string BEAT_SCRIPT = <<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
if ARGV[5] ~= '' then
    local known = redis.call('HGET', KEYS[1], ARGV[4])
    local ok, devices = pcall(cjson.decode, known or '{}')
    if not ok or type(devices) ~= 'table' then devices = {} end
    devices[ARGV[5]] = ARGV[6]
    local ids = {}
    for id in pairs(devices) do ids[#ids + 1] = id end
    table.sort(ids, function(a, b) return (tonumber(devices[a]) or 0) > (tonumber(devices[b]) or 0) end)
    for i = tonumber(ARGV[7]) + 1, #ids do devices[ids[i]] = nil end
    redis.call('HSET', KEYS[1], ARGV[4], cjson.encode(devices))
end
redis.call('EXPIRE', KEYS[1], ARGV[3])
return 1
LUA;

    public function __construct(
        private Redis $redis,
        private string $keyPrefix = 'online:presence:',
    ) {
    }

    public function beat(string $roundId, string $participantId, array $data, int $nowMs, bool $holdsEntry = true): void
    {
        $value = json_encode([...$data, 'lastSeenMs' => $nowMs], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $arguments = [
            // KEYS
            $this->key($roundId),
            // ARGV
            strtolower($participantId) . ($holdsEntry ? '' : self::OTHER_DEVICE_SUFFIX),
            $value,
            (string) self::TTL_SECONDS,
            strtolower($participantId) . self::DEVICES_SUFFIX,
            is_string($data['deviceId'] ?? null) ? $data['deviceId'] : '',
            (string) $nowMs,
            (string) self::MAX_DEVICES,
        ];

        $result = $this->redis->evalSha(sha1(self::BEAT_SCRIPT), $arguments, 1);

        if ($result === false && str_starts_with((string) $this->redis->getLastError(), 'NOSCRIPT')) {
            // Redis restarted (or was never asked before) - EVAL loads the script into its cache
            $this->redis->clearLastError();
            $result = $this->redis->eval(self::BEAT_SCRIPT, $arguments, 1);
        }

        if ($result === false) {
            $error = $this->redis->getLastError();
            $this->redis->clearLastError();

            throw new RuntimeException('Recording online presence failed: ' . ($error ?? 'unknown Redis error'));
        }
    }

    public function forRound(string $roundId): array
    {
        $hash = $this->redis->hGetAll($this->key($roundId));

        if (!is_array($hash)) {
            throw new RuntimeException('Reading online presence failed: ' . ($this->redis->getLastError() ?? 'unknown Redis error'));
        }

        $holders = [];
        $others = [];

        foreach ($hash as $field => $value) {
            if (str_ends_with((string) $field, self::DEVICES_SUFFIX)) {
                continue;
            }

            $beat = json_decode($value, true);

            if (!is_array($beat) || ($beat !== [] && array_is_list($beat))) {
                continue;
            }

            /** @var array<string, mixed> $beat */
            $field = strtolower((string) $field);

            if (str_ends_with($field, self::OTHER_DEVICE_SUFFIX)) {
                $others[substr($field, 0, -strlen(self::OTHER_DEVICE_SUFFIX))] = $beat;
            } else {
                $holders[$field] = $beat;
            }
        }

        return OnlinePresenceRecords::of($holders, $others);
    }

    public function lastSeenOfDevices(string $roundId, string $participantId): array
    {
        $value = $this->redis->hGet($this->key($roundId), strtolower($participantId) . self::DEVICES_SUFFIX);
        $devices = is_string($value) ? json_decode($value, true) : null;
        $lastSeen = [];

        foreach (is_array($devices) ? $devices : [] as $deviceId => $ms) {
            if (is_numeric($ms)) {
                $lastSeen[(string) $deviceId] = (int) $ms;
            }
        }

        return $lastSeen;
    }

    public function lastSeenOfDevicesOfMany(string $roundId, array $participantIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $participantIds)));

        if ($ids === []) {
            return [];
        }

        // One HMGET for all of them
        $values = $this->redis->hMGet($this->key($roundId), array_map(static fn (string $id): string => $id . self::DEVICES_SUFFIX, $ids));
        $lastSeen = [];

        foreach ($ids as $id) {
            $value = is_array($values) ? ($values[$id . self::DEVICES_SUFFIX] ?? null) : null;
            $devices = is_string($value) ? json_decode($value, true) : null;
            $lastSeen[$id] = [];

            foreach (is_array($devices) ? $devices : [] as $deviceId => $ms) {
                if (is_numeric($ms)) {
                    $lastSeen[$id][(string) $deviceId] = (int) $ms;
                }
            }
        }

        return $lastSeen;
    }

    private function key(string $roundId): string
    {
        return $this->keyPrefix . strtolower($roundId);
    }
}
