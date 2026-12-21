<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\MessengerMiddleware;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SpeedPuzzling\Web\Query\GetLiveEventCandidates;
use SpeedPuzzling\Web\Services\LiveEventShortcutChanges;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Services\MessengerMiddleware\ForgetLiveEventShortcutsMiddleware;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\CallbackMiddleware;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\ThrowingCache;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * "Your event is live": a player's cached events are forgotten only once the outermost message committed - not inside
 * a nested one, not inside a transaction opened by hand, never after a rollback - and a cache that is down never turns
 * the committed write into an error
 */
final class ForgetLiveEventShortcutsMiddlewareTest extends TestCase
{
    private const string PLAYER = '019b0000-0000-7000-8000-0000000000aa';
    private const string KEY = 'live-events-v2-' . self::PLAYER;

    public function testForgottenAfterTheOutermostMessageOnly(): void
    {
        $cache = $this->cacheHoldingThePlayer();
        $changes = new LiveEventShortcutChanges();
        $middleware = $this->middleware($changes, $cache, transactionActive: false);

        $seenInside = null;
        $middleware->handle(new Envelope(new stdClass()), new StackMiddleware(new CallbackMiddleware(function () use ($middleware, $changes, $cache, &$seenInside): void {
            // A nested message changes a participant row: the outer one has not committed yet
            $middleware->handle(new Envelope(new stdClass()), new StackMiddleware(new CallbackMiddleware(static fn () => $changes->changed(strtoupper(self::PLAYER)))));
            $seenInside = $cache->hasItem(self::KEY);
        })));

        self::assertTrue($seenInside, 'kept while the outer message runs');
        self::assertFalse($cache->hasItem(self::KEY), 'forgotten after it');
        self::assertSame([], $changes->take());
    }

    public function testNothingForgottenAfterARollback(): void
    {
        $cache = $this->cacheHoldingThePlayer();
        $changes = new LiveEventShortcutChanges();
        $middleware = $this->middleware($changes, $cache, transactionActive: false);

        try {
            $middleware->handle(new Envelope(new stdClass()), new StackMiddleware(new CallbackMiddleware(static function () use ($changes): void {
                $changes->changed(self::PLAYER);

                throw new RuntimeException('Rolled back');
            })));
            self::fail('The exception goes on');
        } catch (RuntimeException) {
        }

        self::assertTrue($cache->hasItem(self::KEY));
        self::assertSame([], $changes->take(), 'the rolled-back change is dropped');

        // Inside a transaction somebody opened by hand: it waits for the next message after their commit
        $inTransaction = $this->middleware($changes, $cache, transactionActive: true);
        $inTransaction->handle(new Envelope(new stdClass()), new StackMiddleware(new CallbackMiddleware(static fn () => $changes->changed(self::PLAYER))));
        self::assertTrue($cache->hasItem(self::KEY));
        self::assertSame([self::PLAYER], $changes->take());
    }

    public function testACacheThatIsDownNeverFailsTheMessage(): void
    {
        $changes = new LiveEventShortcutChanges();
        $logger = new InMemoryLogger();
        $middleware = $this->middleware($changes, new ThrowingCache(), transactionActive: false, logger: $logger);

        $envelope = new Envelope(new stdClass());
        self::assertSame($envelope, $middleware->handle($envelope, new StackMiddleware(new CallbackMiddleware(static fn () => $changes->changed(self::PLAYER)))));
        self::assertTrue($logger->hasRecord('warning', 'could not forget'));
    }

    private function cacheHoldingThePlayer(): ArrayAdapter
    {
        $cache = new ArrayAdapter();
        $cache->get(self::KEY, static fn (): array => []);

        return $cache;
    }

    private function middleware(LiveEventShortcutChanges $changes, CacheInterface $cache, bool $transactionActive, null|InMemoryLogger $logger = null): ForgetLiveEventShortcutsMiddleware
    {
        $connection = self::createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn($transactionActive);
        $logger ??= new InMemoryLogger();

        return new ForgetLiveEventShortcutsMiddleware(
            $changes,
            new LiveEventShortcuts(new GetLiveEventCandidates($connection), new MockClock(TestClock::now()), $cache, $logger),
            $connection,
            $logger,
        );
    }
}
