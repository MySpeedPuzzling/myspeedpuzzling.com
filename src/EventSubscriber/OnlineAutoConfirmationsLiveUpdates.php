<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Tells the organisers' open pages of a round (review, results desk, displays, studio) about the results an automatic
 * confirmation wrote (docs/features/online-competitions/join-link.md §3.2) - the worker's twin of what
 * ConfirmOnlineResultController does after a reviewer's confirmation. The handlers return the changed entry refs; this
 * runs once the worker handled the message, i.e. after its transaction committed - never from a handler, whose
 * transaction may still roll back (CompetitionDisplayLiveUpdatesTest). A Mercure failure is only logged there.
 */
final readonly class OnlineAutoConfirmationsLiveUpdates implements EventSubscriberInterface
{
    public function __construct(
        private OfficialResultsLiveUpdates $liveUpdates,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageHandledEvent::class => 'onHandled'];
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();

        if (!$message instanceof AutoConfirmOnlineFinish && !$message instanceof AutoConfirmOnlineRound && !$message instanceof ReleaseAdvanceRuns) {
            return;
        }

        $changed = $envelope->last(HandledStamp::class)?->getResult();

        if (!is_array($changed) || $changed === []) {
            return;
        }

        $refs = array_values(array_filter($changed, is_string(...)));
        $this->liveUpdates->entriesChanged($message->roundId, $refs);
    }
}
