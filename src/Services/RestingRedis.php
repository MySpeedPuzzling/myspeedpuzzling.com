<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Redis;
use RedisException;
use SensitiveParameter;

/**
 * A connection that is not tried again and again: while its Redis is away, each request of each process would wait for the
 * connection's timeout - once per call. After one that failed, the others of this process (a FrankenPHP worker thread, the
 * messenger consumer) are refused at once for REST_MS, like the failed one, then one of them tries again. Nothing that works
 * ever rests, and a connection lost in the middle of its work is first opened anew (LostRedisConnections).
 *
 * The moment is static on purpose: it belongs to the process, not to a request, and says nothing of any user.
 */
class RestingRedis extends Redis
{
    public const int REST_MS = 5_000;
    public const string RESTING = 'it did not answer a moment ago';

    /** @var array<string, int> server => until when it is left alone */
    private static array $restsUntilMs = [];

    private string $server = '';

    /**
     * @param null|array{auth?: array{null|false|string, string}|array{string}, stream?: array<string, mixed>} $context
     *
     * @throws RedisException
     */
    public function connect(string $host, int $port = 6379, float $timeout = 0, null|string $persistent_id = null, int $retry_interval = 0, float $read_timeout = 0, #[SensitiveParameter] null|array $context = null): bool
    {
        $this->server = $host . ':' . $port;

        if ($this->nowMs() < (self::$restsUntilMs[$this->server] ?? PHP_INT_MIN)) {
            throw new RedisException(self::RESTING);
        }

        return $this->orRest(fn (): bool => parent::connect($host, $port, $timeout, $persistent_id, $retry_interval, $read_timeout, $context));
    }

    /**
     * RedisAdapter's first command on every new connection: a Redis that hangs takes the connection and answers nothing
     *
     * @throws RedisException
     */
    public function select(int $db): Redis|bool
    {
        return $this->orRest(fn (): Redis|bool => parent::select($db));
    }

    protected function nowMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }

    /**
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     *
     * @throws RedisException
     */
    private function orRest(callable $do): mixed
    {
        try {
            $done = $do();
        } catch (RedisException $e) {
            $this->rest();

            throw $e;
        }

        if ($done === false) {
            $this->rest();
        } else {
            unset(self::$restsUntilMs[$this->server]);
        }

        return $done;
    }

    private function rest(): void
    {
        self::$restsUntilMs[$this->server] = $this->nowMs() + self::REST_MS;
    }
}
