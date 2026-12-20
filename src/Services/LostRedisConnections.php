<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Redis;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * A connection whose Redis did not come back within phpredis' own few tries is given up for good: every later call throws
 * "Redis server went away", although Redis is up again. A FrankenPHP worker keeps its connection between requests, so after
 * a minute without redis-state nobody's heartbeat was stored until each worker was restarted. The messenger consumer keeps
 * its own likewise, and works on the same event's presence. After the answer, the message or the command such a connection
 * is let go - the next use opens a new one (RestingRedis: not while the server does not answer). One that works is never
 * touched, one that was not used never opened.
 */
#[AsEventListener(event: KernelEvents::TERMINATE, priority: -1024)]
#[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -1024)]
#[AsEventListener(event: WorkerMessageHandledEvent::class, priority: -1024)]
#[AsEventListener(event: WorkerMessageFailedEvent::class, priority: -1024)]
final readonly class LostRedisConnections
{
    public function __construct(
        #[Autowire(service: 'api_usage.redis')]
        private Redis $state,
        #[Autowire(service: 'online_rate_limiter.redis')]
        private Redis $rateLimits,
    ) {
    }

    public function __invoke(): void
    {
        foreach ([$this->state, $this->rateLimits] as $redis) {
            if ($redis instanceof LazyObjectInterface && $redis->isLazyObjectInitialized() && $redis->isConnected() === false) {
                $redis->resetLazyObject();
            }
        }
    }
}
