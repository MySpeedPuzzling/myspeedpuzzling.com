<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Redis;
use RuntimeException;
use SpeedPuzzling\Web\Value\OnlineEventSigns;
use SpeedPuzzling\Web\Value\OnlinePeopleSeen;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;

/**
 * Presence in the `redis-state` instance (docs/features/online-competitions/README.md §5.6): one hash per round,
 * `{prefix}{roundId}`, field = the participant id, value = the last heartbeat of the device holding their entry as JSON
 * with `lastSeenMs`; another device's beat goes to the field `{participantId}#other` (OTHER_DEVICE_SUFFIX), never over
 * the holder's; `{participantId}#devices` (DEVICES_SUFFIX) holds when each of the entry's last few devices beat
 * (`{deviceId: ms}`, at most MAX_DEVICES - bounded whatever sends). One Lua call per heartbeat (HSET + EXPIRE, one atomic round trip) - Postgres never sees a heartbeat.
 *
 * seen() is a hash of its own per event, `{prefix}people:{competitionId}`: participant id => JSON of their last few
 * devices, `{deviceId: [since when without a gap, the last beat]}`, whatever round the page showed; `{participantId}#gap`
 * (GAP_SUFFIX) holds the last time none of their devices was there, `[the last beat before, the first after]`; `#signs`
 * (SIGNS_FIELD) when we heard of anybody at all (OnlineEventSigns, the same rules in Lua).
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
    public const string GAP_SUFFIX = '#gap';
    public const string SIGNS_FIELD = '#signs';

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

    // OnlineEventSigns: KEYS[1] = the event's people, ARGV[1..6] = SIGNS_FIELD, now, TTL, GONE_AFTER_MS, OUTAGE_AFTER_MS,
    // MAX_OUTAGES. Moments are strings (cjson rounds a millisecond clock)
    private const string SIGNS_FUNCTIONS = <<<'LUA'
local now, gone = tonumber(ARGV[2]), tonumber(ARGV[4])
local known, signs = pcall(cjson.decode, redis.call('HGET', KEYS[1], ARGV[1]) or '{}')
if not known or type(signs) ~= 'table' then signs = {} end
if type(signs.outages) ~= 'table' then signs.outages = {} end
local function sign()
    local alive = tonumber(signs.alive)
    signs.since = signs.since or ARGV[2]
    if alive and now - alive > tonumber(ARGV[5]) then
        local outages = signs.outages
        outages[#outages + 1] = { signs.alive, ARGV[2] }
        if #outages > tonumber(ARGV[6]) then
            outages[2][1] = outages[1][1]
            table.remove(outages, 1)
        end
    end
    if not alive or now > alive then signs.alive = ARGV[2] end
end
-- of a moment on record, so never before signs.since
local function isGone(from)
    local after = from + gone
    for _, outage in ipairs(signs.outages) do
        if tonumber(outage[2]) > from and tonumber(outage[1]) < after then after = tonumber(outage[2]) + gone end
    end
    return now > after
end
local function keepSigns()
    redis.call('HSET', KEYS[1], ARGV[1], cjson.encode(signs))
    redis.call('EXPIRE', KEYS[1], ARGV[3])
end

LUA;

    // Two people are beating: their beats alone count
    private const string HOSTS_LOOKED_SCRIPT = self::SIGNS_FUNCTIONS . <<<'LUA'
if signs.others and tonumber(signs.beat) - tonumber(signs.others) <= gone and now - tonumber(signs.beat) <= gone then return 1 end
sign()
keepSigns()
return 1
LUA;

    // One field per person: device id => [since when without a gap, the last beat, and once it reported one: its connection to
    // the video hall, since when its camera goes out, when it was reported last] - strings, cjson rounds a millisecond clock
    private const string SEEN_SCRIPT = self::SIGNS_FUNCTIONS . <<<'LUA'
local person, device = ARGV[7], ARGV[8]
-- An outage this beat ends is known before the person's own silence is judged
sign()
if signs.by ~= person then signs.by, signs.others = person, signs.beat end
signs.beat = ARGV[2]
local ok, devices = pcall(cjson.decode, redis.call('HGET', KEYS[1], person) or '{}')
if not ok or type(devices) ~= 'table' then devices = {} end
local function last(id) return type(devices[id]) == 'table' and tonumber(devices[id][2]) or 0 end
local latest = 0
for id in pairs(devices) do latest = math.max(latest, last(id)) end
if latest > 0 and isGone(latest) then
    redis.call('HSET', KEYS[1], ARGV[9], '[' .. string.format('%.0f', latest) .. ',' .. ARGV[2] .. ']')
end
local before = devices[device]
local since = ARGV[2]
if type(before) == 'table' and not isGone(tonumber(before[2]) or 0) then since = before[1] end
local entry = { since, ARGV[2] }
-- ARGV[13]: the device sends no camera any more - its connection is forgotten
if type(before) == 'table' and before[3] and ARGV[13] ~= '1' then entry[3], entry[4], entry[5] = before[3], before[4], before[5] end
if ARGV[11] ~= '' and (not entry[3] or entry[3] == ARGV[11] or tonumber(ARGV[12]) >= (tonumber(entry[4]) or 0)
    or now - (tonumber(entry[5]) or 0) > gone) then
    entry[3], entry[4], entry[5] = ARGV[11], ARGV[12], ARGV[2]
end
devices[device] = entry
local ids = {}
for id in pairs(devices) do ids[#ids + 1] = id end
table.sort(ids, function(a, b) return last(a) > last(b) end)
for i = tonumber(ARGV[10]) + 1, #ids do devices[ids[i]] = nil end
redis.call('HSET', KEYS[1], person, cjson.encode(devices))
keepSigns()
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

        $this->run(self::BEAT_SCRIPT, $arguments);
    }

    /**
     * @param list<string> $arguments the key first
     */
    private function run(string $script, array $arguments): void
    {
        $result = $this->redis->evalSha(sha1($script), $arguments, 1);

        if ($result === false && str_starts_with((string) $this->redis->getLastError(), 'NOSCRIPT')) {
            // Redis restarted (or was never asked before) - EVAL loads the script into its cache
            $this->redis->clearLastError();
            $result = $this->redis->eval($script, $arguments, 1);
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

    public function seen(string $competitionId, string $participantId, string $deviceId, int $nowMs, null|OnlineVideoConnection $connection = null, bool $cameraOff = false): void
    {
        $this->run(self::SEEN_SCRIPT, [
            ...$this->signsArguments($competitionId, $nowMs),
            strtolower($participantId),
            $deviceId,
            strtolower($participantId) . self::GAP_SUFFIX,
            (string) self::MAX_DEVICES,
            $connection === null ? '' : $connection->id,
            $connection === null ? '' : (string) min($connection->sinceMs, $nowMs),
            $connection === null && $cameraOff ? '1' : '',
        ]);
    }

    public function hostsLooked(string $competitionId, int $nowMs): void
    {
        $this->run(self::HOSTS_LOOKED_SCRIPT, $this->signsArguments($competitionId, $nowMs));
    }

    /**
     * @return list<string> the key first, then ARGV[1..6] of SIGNS_FUNCTIONS
     */
    private function signsArguments(string $competitionId, int $nowMs): array
    {
        return [
            $this->peopleKey($competitionId),
            self::SIGNS_FIELD,
            (string) $nowMs,
            (string) self::TTL_SECONDS,
            (string) self::GONE_AFTER_MS,
            (string) OnlineEventSigns::OUTAGE_AFTER_MS,
            (string) OnlineEventSigns::MAX_OUTAGES,
        ];
    }

    public function devicesOfPeople(string $competitionId, array $participantIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $participantIds)));

        if ($ids === []) {
            return [];
        }

        $values = $this->redis->hMGet($this->peopleKey($competitionId), $ids);

        if (!is_array($values)) {
            throw new RuntimeException('Reading who is on the pages of an event failed: ' . ($this->redis->getLastError() ?? 'unknown Redis error'));
        }

        $people = [];

        foreach ($values as $participantId => $value) {
            $devices = is_string($value) ? json_decode($value, true) : null;

            foreach (is_array($devices) ? $devices : [] as $deviceId => $seen) {
                if (is_array($seen) && is_numeric($seen[0] ?? null) && is_numeric($seen[1] ?? null)) {
                    $people[(string) $participantId][(string) $deviceId] = [
                        'sinceMs' => (int) $seen[0],
                        'lastMs' => (int) $seen[1],
                        'connection' => is_string($seen[2] ?? null) ? $seen[2] : null,
                        // SEEN_SCRIPT's entry[5]: the beat that last reported the connection
                        'connectionAtMs' => is_string($seen[2] ?? null) && is_numeric($seen[4] ?? null) ? (int) $seen[4] : null,
                    ];
                }
            }
        }

        return $people;
    }

    public function lastSeenOfPeople(string $competitionId, array $participantIds): OnlinePeopleSeen
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $participantIds)));

        if ($ids === []) {
            return new OnlinePeopleSeen();
        }

        $values = $this->redis->hMGet($this->peopleKey($competitionId), [
            ...$ids,
            self::SIGNS_FIELD,
            ...array_map(static fn (string $id): string => $id . self::GAP_SUFFIX, $ids),
        ]);

        if (!is_array($values)) {
            throw new RuntimeException('Reading who was on the pages of an event failed: ' . ($this->redis->getLastError() ?? 'unknown Redis error'));
        }

        $seen = [];

        foreach ($ids as $id) {
            $devices = is_string($values[$id] ?? null) ? json_decode($values[$id], true) : null;
            $lastMs = 0;

            foreach (is_array($devices) ? $devices : [] as $device) {
                $lastMs = max($lastMs, is_array($device) && is_numeric($device[1] ?? null) ? (int) $device[1] : 0);
            }

            if ($lastMs === 0) {
                continue;
            }

            $value = $values[$id . self::GAP_SUFFIX] ?? null;
            $gap = is_string($value) ? json_decode($value, true) : null;
            $seen[$id] = [
                'lastMs' => $lastMs,
                'gap' => is_array($gap) && is_numeric($gap[0] ?? null) && is_numeric($gap[1] ?? null) ? [(int) $gap[0], (int) $gap[1]] : null,
            ];
        }

        return new OnlinePeopleSeen(self::signs($values[self::SIGNS_FIELD] ?? null), $seen);
    }

    private static function signs(mixed $value): OnlineEventSigns
    {
        $signs = is_string($value) ? json_decode($value, true) : null;

        if (!is_array($signs)) {
            return new OnlineEventSigns();
        }

        $ms = static fn (mixed $moment): null|int => is_numeric($moment) ? (int) $moment : null;
        $outages = [];

        foreach (is_array($signs['outages'] ?? null) ? $signs['outages'] : [] as $outage) {
            $begin = is_array($outage) ? $ms($outage[0] ?? null) : null;
            $end = is_array($outage) ? $ms($outage[1] ?? null) : null;

            if ($begin !== null && $end !== null) {
                $outages[] = [$begin, $end];
            }
        }

        return new OnlineEventSigns(
            sinceMs: $ms($signs['since'] ?? null),
            aliveMs: $ms($signs['alive'] ?? null),
            lastBeatBy: is_string($signs['by'] ?? null) ? $signs['by'] : null,
            lastBeatMs: $ms($signs['beat'] ?? null),
            othersBeatMs: $ms($signs['others'] ?? null),
            outages: $outages,
        );
    }

    // Beside the rounds' hashes: an id of an event is never one of a round
    private function peopleKey(string $competitionId): string
    {
        return $this->keyPrefix . 'people:' . strtolower($competitionId);
    }

    private function key(string $roundId): string
    {
        return $this->keyPrefix . strtolower($roundId);
    }
}
