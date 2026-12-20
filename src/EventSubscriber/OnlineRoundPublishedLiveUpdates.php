<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Tells the open pages of a round that it published its results by itself (docs/features/online-competitions/
 * venue-parts.md §2 "Publishing") - the worker's twin of what PublishRoundResultsController does after a host's click:
 * the round update (results desk, displays, studio and - OnlineBoardSignal - the participants' live boards), and the
 * reveal push when an unboxed round's pictures came out. Runs once the worker handled the message, i.e. after its
 * transaction committed. A Mercure failure is only logged there.
 */
final readonly class OnlineRoundPublishedLiveUpdates implements EventSubscriberInterface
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

        if (!$envelope->getMessage() instanceof PublishOnlineRoundWhenDone) {
            return;
        }

        $published = $envelope->last(HandledStamp::class)?->getResult();

        if (!$published instanceof OnlineRoundPublishedByItself) {
            return;
        }

        $this->liveUpdates->roundChanged($published->roundId);
        $this->liveUpdates->entriesChanged($published->roundId, $published->releasedEntryRefs);

        if ($published->picturesCameOut) {
            $this->liveUpdates->puzzlesRevealed($published->roundId);
        }
    }
}
