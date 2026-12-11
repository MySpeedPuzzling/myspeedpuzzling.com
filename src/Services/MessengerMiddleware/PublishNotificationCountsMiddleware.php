<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MessengerMiddleware;

use Closure;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\PublishNotificationCounts;
use SpeedPuzzling\Web\Services\NotificationCounts\NotificationCountChanges;
use SpeedPuzzling\Web\Services\NotificationCounts\NotificationCountPublisher;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The live bell's one chokepoint (docs/features/notifications.md "Live badge"): every bell row is written by a
 * handler, so when the outermost message is handled and its transaction committed, the players whose rows changed
 * (NotificationCountChanges) get their count published - once each, however many rows and nested messages changed
 * them. A message that throws publishes nothing (its transaction rolled back). Must stay BEFORE (outside)
 * TransactionMiddleware in the bus middleware list.
 *
 * Fail-open: nothing here may turn a committed write into an error. A time's followers (written in the add-result
 * request - NotificationCountChanges::changedOnWorker()), and any batch of more than INLINE_LIMIT players, are handed to
 * the worker in chunks: the add-result request never waits for a count or the hub.
 */
final class PublishNotificationCountsMiddleware implements MiddlewareInterface, ResetInterface
{
    public const int INLINE_LIMIT = 10;

    public const int CHUNK_SIZE = 100;

    private int $depth = 0;

    public function __construct(
        readonly private NotificationCountChanges $changes,
        readonly private NotificationCountPublisher $publisher,
        readonly private Connection $connection,
        readonly private LoggerInterface $logger,
        /**
         * A closure, not the bus: the bus holds this middleware.
         *
         * @var Closure(): MessageBusInterface
         */
        #[AutowireServiceClosure('command_bus')]
        readonly private Closure $messageBus,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->depth++;

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $exception) {
            $this->depth--;

            if ($this->depth === 0) {
                $this->changes->reset();
            }

            throw $exception;
        }

        $this->depth--;

        // A nested message (a sync event inside its parent's transaction) waits for the outermost one; so does a
        // message dispatched inside a transaction somebody opened by hand - the next outermost message publishes
        if ($this->depth === 0 && $this->connection->isTransactionActive() === false) {
            $this->publishChanges();
        }

        return $envelope;
    }

    public function reset(): void
    {
        $this->depth = 0;
    }

    private function publishChanges(): void
    {
        $players = $this->changes->take();
        $onWorker = $this->changes->takeOnWorker();

        if (count($players) > self::INLINE_LIMIT) {
            $onWorker = [...$onWorker, ...array_map('strval', array_keys($players))];
            $players = [];
        }

        // A reader published here needs nothing from the worker
        $onWorker = array_values(array_diff(array_unique($onWorker), array_map('strval', array_keys($players))));

        try {
            foreach (array_chunk($onWorker, self::CHUNK_SIZE) as $chunk) {
                ($this->messageBus)()->dispatch(new PublishNotificationCounts($chunk));
            }

            if ($players !== []) {
                $this->publisher->publish($players);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish the bell counts', [
                'exception' => $exception,
            ]);
        }
    }
}
