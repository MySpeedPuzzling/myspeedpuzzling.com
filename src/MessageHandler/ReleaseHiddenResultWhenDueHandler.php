<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\FollowRoundOfHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReleaseQueue;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * docs/features/hidden-results.md §5, the precise path: due → released now; a round moved later → the row follows it
 * (only from its live message - the one queued for its `release_at`); an older message (a Change time since, a round
 * followed already) is dropped. A round moved earlier is caught by the sweep (at most 15 minutes late).
 *
 * A due row whose puzzle a competition still keeps secret (§8) waits for the reveal: with a stored reveal moment
 * (automatic, scheduled) one more message is queued for just after it - only from here, never from the sweep, so a row
 * has one such chain at a time; a manual or stopwatch reveal has no moment - the sweep shows it within 15 minutes.
 */
#[AsMessageHandler]
readonly final class ReleaseHiddenResultWhenDueHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private HiddenResultReleaseQueue $releaseQueue,
    ) {
    }

    public function __invoke(ReleaseHiddenResultWhenDue $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null || $hiddenResult->status !== HiddenResultStatus::Waiting) {
            return;
        }

        if (ReleaseHiddenResultHandler::effectiveReleaseAt($hiddenResult) <= $this->clock->now()) {
            $id = $hiddenResult->id->toString();
            $puzzleId = $hiddenResult->puzzle->id->toString();
            $outcome = $this->messageBus->dispatch(new ReleaseHiddenResult($id))->last(HandledStamp::class)?->getResult();

            if ($outcome === HiddenResultReleaseOutcome::WaitingForReveal) {
                $revealsAt = $this->secretPuzzleAccess->pendingReveal($puzzleId)?->revealsAt;

                // A second after it: the reveal holds while hide_until > now
                if ($revealsAt !== null) {
                    $this->releaseQueue->queue($id, $revealsAt->modify('+1 second'));
                }
            }

            return;
        }

        // Not due: only the row's live message follows the round, every older one is stale
        if ($message->dueAt->getTimestamp() === $hiddenResult->releaseAt->getTimestamp()) {
            $this->messageBus->dispatch(new FollowRoundOfHiddenResult($hiddenResult->id->toString(), $message->dueAt));
        }
    }
}
