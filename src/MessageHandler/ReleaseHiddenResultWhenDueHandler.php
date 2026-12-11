<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\FollowRoundOfHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/hidden-results.md §5, the precise path: due → released now; a round moved later → the row follows it
 * (only from its live message - the one queued for its `release_at`); an older message (a Change time since, a round
 * followed already) is dropped. A round moved earlier is caught by the sweep (at most 15 minutes late).
 */
#[AsMessageHandler]
readonly final class ReleaseHiddenResultWhenDueHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ReleaseHiddenResultWhenDue $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null || $hiddenResult->status !== HiddenResultStatus::Waiting) {
            return;
        }

        if (ReleaseHiddenResultHandler::effectiveReleaseAt($hiddenResult) <= $this->clock->now()) {
            $this->messageBus->dispatch(new ReleaseHiddenResult($hiddenResult->id->toString()));

            return;
        }

        // Not due: only the row's live message follows the round, every older one is stale
        if ($message->dueAt->getTimestamp() === $hiddenResult->releaseAt->getTimestamp()) {
            $this->messageBus->dispatch(new FollowRoundOfHiddenResult($hiddenResult->id->toString(), $message->dueAt));
        }
    }
}
