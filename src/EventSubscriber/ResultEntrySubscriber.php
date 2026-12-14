<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RecordResultEntry;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * From which app or web device a result was added (ResultEntry). The add form only leaves a note on the request - no
 * query, nothing that can throw - and the row is written here, after the response has gone out: whatever fails, the
 * result is saved and answered already.
 */
final readonly class ResultEntrySubscriber implements EventSubscriberInterface
{
    private const string ATTRIBUTE = '_saved_result';

    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public static function noteSavedResult(Request $request, string $resultId, string $playerId): void
    {
        $request->attributes->set(self::ATTRIBUTE, [$resultId, $playerId]);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $saved = $event->getRequest()->attributes->get(self::ATTRIBUTE);

        if (!is_array($saved) || !is_string($saved[0] ?? null) || !is_string($saved[1] ?? null)) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RecordResultEntry($saved[0], $saved[1], ClientDevice::fromRequest($event->getRequest())));
        } catch (\Throwable $e) {
            $this->logger->error('Failed to record where a result was added from', [
                'exception' => $e,
            ]);
        }
    }
}
