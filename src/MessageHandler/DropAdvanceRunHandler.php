<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceEvent;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunGoing;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class DropAdvanceRunHandler
{
    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private PlayerRepository $playerRepository,
        private AdvanceRunGoing $advanceRunGoing,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return list<string> the participants whose round page opens again
     *
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(DropAdvanceRun $message): array
    {
        $run = $this->runRepository->getToChange($message->roundId, $message->runId);

        if ($run->onlineEntry->entry->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        if ($run->status !== $message->seenStatus) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::CHANGED_MEANWHILE);
        }

        // "Let them solve it live": the round is over for a recording begun after it
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound !== null && AdvanceWindow::of($onlineRound, $this->clock->now())->isAfterTheRound($run->startedAtMs)) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_ALLOWED);
        }

        $runs = $this->runRepository->ofOnlineEntry($run->onlineEntry->id->toString());

        // Every run of theirs: somebody who tapped Done once has solved the puzzle, whatever came after it
        foreach ($runs as $one) {
            $tapped = array_any(
                $this->eventRepository->ofRun($one->id->toString()),
                static fn (OnlineAdvanceEvent $event): bool => $event->type === OnlineEventType::FinishButton,
            );

            if ($one->finishedAtMs !== null || $one->status === OnlineAdvanceRunStatus::Accepted || ($tapped && OnlineAdvanceOutcome::of($one, $this->eventRepository->ofRun($one->id->toString()))->finish !== null)) {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::HAS_DONE);
            }
        }

        // They are at one of them now (another try after this recording, too): their solve is not taken away from them
        if (array_any($runs, $this->advanceRunGoing->isGoing(...))) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::STILL_SOLVING);
        }

        $host = $this->playerRepository->get($message->actingPlayerId);

        foreach ($runs as $one) {
            if ($one->status !== OnlineAdvanceRunStatus::Dropped) {
                $one->drop($host, $this->clock->now());
            }
        }

        // The live round is theirs to solve again - after the commit
        $this->messageBus->dispatch(new SignalAdvanceRunMoved($run->id->toString()), [new DispatchAfterCurrentBusStamp()]);

        return [$run->onlineEntry->entry->participant->id->toString()];
    }
}
