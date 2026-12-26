<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use RedisException;
use SpeedPuzzling\Web\Services\RestingRedis;
use Symfony\Component\Cache\Adapter\RedisAdapter;

final class RestingRedisTest extends TestCase
{
    /**
     * RestingRedis remembers by address for the whole process, and the system may give a port again as soon as it is
     * closed: each test takes numbers no test before it had, or a server of an earlier one still "rests" on its port
     *
     * @var array<int, true>
     */
    private static array $usedPorts = [];

    /** @var array<int, resource> port => the server open on it */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            fclose($server);
        }

        $this->servers = [];
    }

    /**
     * Every request of a worker would wait for the connection again - they fail at once for a while instead
     */
    public function testAServerThatIsAwayIsAskedOnceInAWhile(): void
    {
        $port = $this->openServer();
        $this->close($port);
        self::assertStringNotContainsString(RestingRedis::RESTING, $this->refusal(0, $port), 'asked for real');

        // It is back: whoever is let in now was really asked again
        $this->reopen($port);
        self::assertStringContainsString(RestingRedis::RESTING, $this->refusal(RestingRedis::REST_MS - 1, $port));
        self::assertTrue(self::at(RestingRedis::REST_MS)->connect('127.0.0.1', $port, 0.5));

        // ... and nothing is left of it
        self::assertTrue(self::at(RestingRedis::REST_MS + 1)->connect('127.0.0.1', $port, 0.5));
    }

    public function testAnotherServerIsAskedAllTheSame(): void
    {
        // Both open before the first one goes: two ports for sure
        $away = $this->openServer();
        $port = $this->openServer();
        $this->close($away);
        self::assertStringNotContainsString(RestingRedis::RESTING, $this->refusal(0, $away), 'asked for real');
        self::assertStringContainsString(RestingRedis::RESTING, $this->refusal(1, $away));

        self::assertTrue(self::at(1)->connect('127.0.0.1', $port, 0.5));
    }

    /**
     * It takes connections but does not answer: Symfony's first command after connecting shows it
     */
    public function testAServerThatDoesNotAnswerRestsToo(): void
    {
        $port = $this->openServer();
        $options = ['class' => self::at(0)::class, 'timeout' => 0.5, 'read_timeout' => 0.05];

        foreach ([false, true] as $resting) {
            try {
                RedisAdapter::createConnection('redis://127.0.0.1:' . $port, $options);
                self::fail('Nobody answers there.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($resting, str_contains($e->getMessage(), RestingRedis::RESTING), $e->getMessage());
            }
        }
    }

    private function refusal(int $atMs, int $port): string
    {
        try {
            $connected = @self::at($atMs)->connect('127.0.0.1', $port, 0.5);
        } catch (RedisException $e) {
            return $e->getMessage();
        }

        self::assertFalse($connected);

        return '';
    }

    private static function at(int $nowMs): RestingRedis
    {
        $redis = new class () extends RestingRedis {
            public static int $atMs = 0;

            protected function nowMs(): int
            {
                return self::$atMs;
            }
        };
        $redis::$atMs = $nowMs;

        return $redis;
    }

    /**
     * A server that takes connections and answers nothing, open until close() or the end of the test
     *
     * @return int its port, never used before in this process
     */
    private function openServer(): int
    {
        do {
            $server = stream_socket_server('tcp://127.0.0.1:0');
            self::assertNotFalse($server);
            $name = stream_socket_get_name($server, false);
            self::assertIsString($name);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            // A used port is held open too, so the system cannot offer it again
            $this->servers[$port] = $server;
        } while (isset(self::$usedPorts[$port]));

        self::$usedPorts[$port] = true;

        return $port;
    }

    private function close(int $port): void
    {
        fclose($this->servers[$port]);
        unset($this->servers[$port]);
    }

    private function reopen(int $port): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:' . $port);
        self::assertNotFalse($server);
        $this->servers[$port] = $server;
    }
}
