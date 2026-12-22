<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MessengerMiddleware;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\LiveEventShortcutChanges;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md): once the outermost message has been handled and its
 * transaction committed, the players whose participant rows changed (LiveEventShortcutChanges) have their cached events
 * forgotten - the next page asks again and sees the committed rows. A message that throws forgets nothing (rolled back).
 * Must stay BEFORE (outside) TransactionMiddleware in the bus middleware list, like PublishNotificationCountsMiddleware.
 *
 * Fail-open: a cache that cannot be reached never turns a committed write into an error - the entry runs out by itself
 * (LiveEventShortcuts::CACHE_SECONDS).
 */
final class ForgetLiveEventShortcutsMiddleware implements MiddlewareInterface, ResetInterface
{
    private int $depth = 0;

    public function __construct(
        readonly private LiveEventShortcutChanges $changes,
        readonly private LiveEventShortcuts $liveEventShortcuts,
        readonly private Connection $connection,
        readonly private LoggerInterface $logger,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->depth++;

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (Throwable $exception) {
            $this->depth--;

            if ($this->depth === 0) {
                $this->changes->reset();
            }

            throw $exception;
        }

        $this->depth--;

        // A nested message waits for the outermost one; so does one inside a transaction somebody opened by hand
        if ($this->depth === 0 && $this->connection->isTransactionActive() === false) {
            $this->forgetChanged();
        }

        return $envelope;
    }

    public function reset(): void
    {
        $this->depth = 0;
    }

    private function forgetChanged(): void
    {
        $playerIds = $this->changes->take();

        if ($playerIds === []) {
            return;
        }

        // One round trip for all of them; a failure names every one it could not forget, none is dropped silently
        try {
            $forgotten = $this->liveEventShortcuts->forget($playerIds);
            $exception = null;
        } catch (Throwable $exception) {
            $forgotten = false;
        }

        if ($forgotten === false) {
            $this->logger->warning('"Your event is live" could not forget the players\' events - they run out by themselves', [
                'exception' => $exception,
                'player_ids' => $playerIds,
            ]);
        }
    }
}
