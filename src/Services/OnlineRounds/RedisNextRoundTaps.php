<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use Redis;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * NextRoundTaps in the `redis-state` instance (never evicts, written to disk): `{prefix}{participantId}` and
 * `{prefix}round:{roundId}` = epoch ms, `{prefix}stays:{roundId}` = a hash participant id => "round id|epoch ms". It is capped
 * at 64 MB, so every key expires: a page stays at most OnlineAccess::STAY_AT_MOST_SECONDS, a moment older than that decides
 * nothing. Stateless between requests apart from the shared connection (FrankenPHP worker mode).
 */
final readonly class RedisNextRoundTaps implements NextRoundTaps
{
    public const int TTL_SECONDS = 24 * 3600;
    public const int STAYS_TTL_SECONDS = 3600;

    public function __construct(
        #[Autowire(service: 'api_usage.redis')]
        private Redis $redis,
        private LoggerInterface $logger,
        private string $keyPrefix = 'online:next-round:',
    ) {
    }

    /**
     * A write that fails throws: the page says so and the button stays
     */
    public function record(string $participantId, string $nextRoundId, int $atMs): void
    {
        $this->set($this->keyPrefix . strtolower($participantId), $atMs);
        $this->redis->hDel($this->staysKey($nextRoundId), strtolower($participantId));
    }

    public function recordForEverybody(string $nextRoundId, int $atMs, bool $onlyIfKnown = false): void
    {
        $known = $this->redis->get($this->roundKey($nextRoundId));

        if (self::isMoment($known) ? (int) $known >= $atMs : $onlyIfKnown) {
            return;
        }

        $this->set($this->roundKey($nextRoundId), $atMs);
    }

    public function lastOf(string $participantId, string $nextRoundId): null|int
    {
        return $this->latest([$this->keyPrefix . strtolower($participantId), $this->roundKey($nextRoundId)]);
    }

    public function calledAt(string $nextRoundId): null|int
    {
        return $this->latest([$this->roundKey($nextRoundId)]);
    }

    /**
     * @param non-empty-list<string> $keys
     */
    private function latest(array $keys): null|int
    {
        try {
            $moments = $this->redis->mGet($keys);
        } catch (\Throwable $e) {
            // Asked by every page that stays, every few seconds: no warning each time (Sentry's hourly cap) - that redis-state
            // is gone is said by the presence
            $this->logger->info('Reading who went on to the next round failed - the page shows the round before', ['exception' => $e]);

            return null;
        }

        $moments = array_map(intval(...), array_filter(is_array($moments) ? $moments : [], self::isMoment(...)));

        return $moments === [] ? null : max($moments);
    }

    public function stays(string $participantId, string $nextRoundId, string $roundId, int $nowMs): void
    {
        $key = $this->staysKey($nextRoundId);
        $this->redis->hSet($key, strtolower($participantId), strtolower($roundId) . '|' . $nowMs);
        $this->redis->expire($key, self::STAYS_TTL_SECONDS);
    }

    public function staying(string $nextRoundId, int $nowMs): array
    {
        $pages = $this->redis->hGetAll($this->staysKey($nextRoundId));

        if (!is_array($pages) || $pages === []) {
            return [];
        }

        $calledAt = $this->redis->get($this->roundKey($nextRoundId));
        $sinceMs = max($nowMs - OnlinePresence::GONE_AFTER_MS, self::isMoment($calledAt) ? (int) $calledAt : 0);
        $staying = [];

        foreach ($pages as $participantId => $page) {
            [$roundId, $seenMs] = [...explode('|', (string) $page, 2), ''];

            if (self::isMoment($seenMs) && (int) $seenMs > $sinceMs) {
                $staying[(string) $participantId] = ['roundId' => $roundId, 'seenMs' => (int) $seenMs];
            }
        }

        return $staying;
    }

    private function set(string $key, int $atMs): void
    {
        if ($this->redis->set($key, (string) $atMs, ['ex' => self::TTL_SECONDS]) === false) {
            $error = $this->redis->getLastError();
            $this->redis->clearLastError();

            throw new RuntimeException('That somebody went on to the next round was not stored: ' . $error);
        }
    }

    /**
     * @phpstan-assert-if-true numeric-string $value
     */
    private static function isMoment(mixed $value): bool
    {
        return is_string($value) && ctype_digit($value);
    }

    private function roundKey(string $roundId): string
    {
        return $this->keyPrefix . 'round:' . strtolower($roundId);
    }

    private function staysKey(string $roundId): string
    {
        return $this->keyPrefix . 'stays:' . strtolower($roundId);
    }
}
