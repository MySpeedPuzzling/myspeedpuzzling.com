<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MessengerMiddleware;

use SpeedPuzzling\Web\Services\Leagues\LeagueKindGuard;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Refuses a season's message for a ranking over time and the other way round (LeagueKindGuard) - innermost, so the
 * league is read under its lock and in the handler's transaction, where the handler finds it loaded.
 */
final readonly class LeagueKindMiddleware implements MiddlewareInterface
{
    public function __construct(
        private LeagueKindGuard $guard,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->guard->checkMessage($envelope->getMessage());

        return $stack->next()->handle($envelope, $stack);
    }
}
