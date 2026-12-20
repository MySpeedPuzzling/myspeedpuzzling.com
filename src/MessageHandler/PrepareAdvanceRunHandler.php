<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineParticipantNotEntered;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Message\PrepareAdvanceRun;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryResolver;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Value\OnlineAdvanceCode;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class PrepareAdvanceRunHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineEntryResolver $onlineEntryResolver,
        private AdvanceSolving $advanceSolving,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OnlineAdvanceRefused
     * @throws OnlineRoundNotOnline
     * @throws OnlineParticipantNotEntered
     */
    public function __invoke(PrepareAdvanceRun $message): OnlineAdvanceRun
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId) ?? throw new OnlineRoundNotOnline();
        $problem = $this->advanceSolving->problem($onlineRound, $participant);

        if ($problem !== null) {
            throw new OnlineAdvanceRefused($problem);
        }

        $onlineEntry = $this->onlineEntryResolver->resolve($participant, $message->roundId, forAdvance: true);

        if (OnlineResultConfirmation::entryOf($onlineEntry->entry)->officialResult()->isNone() === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::HAS_RESULT);
        }

        $now = $this->clock->now();
        $latest = $this->runRepository->latestOf($onlineEntry->id->toString());

        if ($latest !== null && $latest->status === OnlineAdvanceRunStatus::Prepared) {
            if ($latest->isCodeValid($now) === false) {
                $latest->renewCode(OnlineAdvanceCode::generate(), $now);
                $this->cameraGoes($latest);
            }

            return $latest;
        }

        // One try - also a dropped recording: its person solves the round live, unless a host gives another one
        // Nor beside a recording that waits for the hosts, although another try was given before it arrived: they decide first
        if ($latest !== null && ($latest->anotherTryAt === null || $latest->mayBeFollowedByAnother() === false)) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::ONE_TRY);
        }

        $run = new OnlineAdvanceRun(
            id: Uuid::fromString($message->runId),
            onlineEntry: $onlineEntry,
            startedBy: $participant,
            code: OnlineAdvanceCode::generate(),
            codeMadeAt: $now,
            createdAt: $now,
        );
        $this->runRepository->save($run);
        $this->cameraGoes($run);

        return $run;
    }

    /**
     * From now on nobody but the hosts sees their camera (AdvanceCamera) - after the commit
     */
    private function cameraGoes(OnlineAdvanceRun $run): void
    {
        $this->messageBus->dispatch(new SignalAdvanceRunMoved($run->id->toString(), cameraGoes: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
