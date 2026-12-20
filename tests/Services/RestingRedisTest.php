<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use RedisException;
use SpeedPuzzling\Web\Services\RestingRedis;
use Symfony\Component\Cache\Adapter\RedisAdapter;

final class RestingRedisTest extends TestCase
{
    /** @var null|resource */
    private mixed $server = null;

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            fclose($this->server);
        }
    }

    /**
     * Every request of a worker would wait for the connection again - they fail at once for a while instead
     */
    public function testAServerThatIsAwayIsAskedOnceInAWhile(): void
    {
        $port = $this->freePort();
        self::assertStringNotContainsString(RestingRedis::RESTING, $this->refusal(0, $port), 'asked for real');

        // It is back: whoever is let in now was really asked again
        $this->listen($port);
        self::assertStringContainsString(RestingRedis::RESTING, $this->refusal(RestingRedis::REST_MS - 1, $port));
        self::assertTrue(self::at(RestingRedis::REST_MS)->connect('127.0.0.1', $port, 0.5));

        // ... and nothing is left of it
        self::assertTrue(self::at(RestingRedis::REST_MS + 1)->connect('127.0.0.1', $port, 0.5));
    }

    public function testAnotherServerIsAskedAllTheSame(): void
    {
        $this->refusal(0, $this->freePort());
        $port = $this->freePort();
        $this->listen($port);

        self::assertTrue(self::at(1)->connect('127.0.0.1', $port, 0.5));
    }

    /**
     * It takes connections but does not answer: Symfony's first command after connecting shows it
     */
    public function testAServerThatDoesNotAnswerRestsToo(): void
    {
        $port = $this->freePort();
        $this->listen($port);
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

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $name = stream_socket_get_name($server, false);
        self::assertIsString($name);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function listen(int $port): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:' . $port);
        self::assertNotFalse($server);
        $this->server = $server;
    }
}
