<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Somebody whose Done was undone (or who tapped "Keep puzzling") is solving again - their microphone and hand in the
 * lounge go (venue-parts.md §4 "Who gets in": not while still solving). Called by the events controller after a commit
 * that moved the board; never fails the events' answer.
 */
final readonly class LoungeSolvingAgain
{
    public function __construct(
        private LoungeAccess $loungeAccess,
        private LoungeSignal $loungeSignal,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function check(OnlineAccessContext $access): void
    {
        try {
            $day = $this->loungeAccess->dayOf($access);

            if ($day === null || $this->loungeAccess->isStillSolving($access->participant, $access->round, $access->entry !== null, fresh: true) === false) {
                return;
            }

            $changed = $this->messageBus->dispatch(new StopSpeaking(
                $access->competition->id->toString(),
                $day->scope,
                $access->participant->id->toString(),
            ))->last(HandledStamp::class)?->getResult();

            if ($changed === true) {
                $this->loungeSignal->venueChanged($day);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not close the lounge voice of somebody solving again', ['exception' => $exception]);
        }
    }
}
