<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Queues the precise release of a hidden result (docs/features/hidden-results.md §5): one ReleaseHiddenResultWhenDue
 * on `async`, delayed until $dueAt. Dispatched inside the handler's transaction, so the message is committed with the
 * row (the doctrine transport) - a rolled-back save queues nothing.
 */
readonly final class HiddenResultReleaseQueue
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function queue(string $hiddenResultId, DateTimeImmutable $dueAt): void
    {
        $dueAt = HiddenUntil::utcSeconds($dueAt);
        $delayMs = max(0, ($dueAt->getTimestamp() - $this->clock->now()->getTimestamp()) * 1000);

        $this->messageBus->dispatch(
            new ReleaseHiddenResultWhenDue(strtolower($hiddenResultId), $dueAt),
            [new DelayStamp($delayMs)],
        );
    }
}
