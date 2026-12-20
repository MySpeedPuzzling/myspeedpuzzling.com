<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use Redis;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * NextRoundTaps in the `redis-state` instance (never evicts, written to disk): one key per person, `{prefix}{participantId}`
 * = epoch ms. It is capped at 64 MB, so every key expires: after TTL_SECONDS the page shows the result again when their next
 * round is still further away. Stateless between requests apart from the shared connection (FrankenPHP worker mode).
 */
final readonly class RedisNextRoundTaps implements NextRoundTaps
{
    public const int TTL_SECONDS = 30 * 24 * 3600;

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
    public function record(string $participantId, int $atMs): void
    {
        if ($this->redis->set($this->key($participantId), (string) $atMs, ['ex' => self::TTL_SECONDS]) === false) {
            $error = $this->redis->getLastError();
            $this->redis->clearLastError();

            throw new RuntimeException('The tap to the next round was not stored: ' . $error);
        }
    }

    public function lastOf(string $participantId): null|int
    {
        try {
            $atMs = $this->redis->get($this->key($participantId));
        } catch (\Throwable $e) {
            $this->logger->warning('Reading a tap to the next round failed - the page shows the round before', ['exception' => $e]);

            return null;
        }

        return is_string($atMs) && ctype_digit($atMs) ? (int) $atMs : null;
    }

    private function key(string $participantId): string
    {
        return $this->keyPrefix . strtolower($participantId);
    }
}
