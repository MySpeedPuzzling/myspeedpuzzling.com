<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use ArrayObject;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use SpeedPuzzling\Web\Services\LostRedisConnections;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\VarExporter\LazyObjectInterface;

final class LostRedisConnectionsTest extends KernelTestCase
{
    public function testOnlyAConnectionThatWasGivenUpIsLetGo(): void
    {
        /** @var ArrayObject<int, string> $letGo */
        $letGo = new ArrayObject();

        (new LostRedisConnections(self::connection('lost', true, false, $letGo), self::connection('working', true, true, $letGo)))();
        (new LostRedisConnections(self::connection('not used', false, false, $letGo), new Redis()))();

        self::assertSame(['lost'], $letGo->getArrayCopy());
    }

    /**
     * A FrankenPHP worker, the messenger consumer and a console command that stays
     */
    #[TestWith([KernelEvents::TERMINATE])]
    #[TestWith([WorkerMessageHandledEvent::class])]
    #[TestWith([WorkerMessageFailedEvent::class])]
    #[TestWith([ConsoleEvents::TERMINATE])]
    public function testItLooksAfterEveryPieceOfWork(string $event): void
    {
        self::bootKernel();
        $listeners = self::getContainer()->get(EventDispatcherInterface::class)->getListeners($event);

        self::assertNotEmpty(array_filter($listeners, static fn (mixed $listener): bool => is_array($listener) && $listener[0] instanceof LostRedisConnections));
    }

    /**
     * Like Symfony's lazy RedisProxy
     *
     * @param ArrayObject<int, string> $letGo
     */
    private static function connection(string $name, bool $used, bool $connected, ArrayObject $letGo): Redis
    {
        return new class ($name, $used, $connected, $letGo) extends Redis implements LazyObjectInterface {
            /**
             * @param ArrayObject<int, string> $letGo
             */
            public function __construct(
                private readonly string $name,
                private readonly bool $used,
                private readonly bool $connected,
                private readonly ArrayObject $letGo,
            ) {
            }

            public function isConnected(): bool
            {
                return $this->connected;
            }

            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                return $this->used;
            }

            public function initializeLazyObject(): object
            {
                return $this;
            }

            public function resetLazyObject(): bool
            {
                $this->letGo[] = $this->name;

                return true;
            }
        };
    }
}
