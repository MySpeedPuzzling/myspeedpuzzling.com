<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Closure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * The handler at the end of a middleware stack in a unit test: runs the callback, hands the envelope back
 */
final readonly class CallbackMiddleware implements MiddlewareInterface
{
    /**
     * @param Closure(): mixed $callback
     */
    public function __construct(
        private Closure $callback,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        ($this->callback)();

        return $envelope;
    }
}
