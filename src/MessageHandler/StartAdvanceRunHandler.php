<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotOnline;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Message\StartAdvanceRun;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class StartAdvanceRunHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineEntryMediaRepository $mediaRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private AdvanceSolving $advanceSolving,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     * @throws OnlineRoundNotOnline
     */
    public function __invoke(StartAdvanceRun $message): OnlineAdvanceRun
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId) ?? throw new OnlineRoundNotOnline();
        $run = $this->advanceSolving->runOf($message->roundId, $participant);

        if ($run === null || $run->id->toString() !== strtolower($message->runId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        // Another request of theirs may have moved it on while this one waited
        $run = $this->runRepository->getToChange($message->roundId, $run->id->toString());

        if ($run->status === OnlineAdvanceRunStatus::Running) {
            return $run;
        }

        if ($run->status !== OnlineAdvanceRunStatus::Prepared) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::ONE_TRY);
        }

        $problem = $this->advanceSolving->problem($onlineRound, $participant);

        if ($problem !== null) {
            throw new OnlineAdvanceRefused($problem);
        }

        $now = $this->clock->now();

        if ($run->isCodeValid($now) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::CODE_EXPIRED);
        }

        // Given for this very recording, not for the one before. Lost on its way, the page sends it again and then starts
        if ($this->eventRepository->hasConsent($run->id->toString()) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_CONSENT);
        }

        if ($this->mediaRepository->boxPictureOf($run) === null) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_BOX_PICTURE);
        }

        $run->start(
            RoundClock::milliseconds($now) + OnlineAdvanceRun::COUNTDOWN_SECONDS * 1000,
            $onlineRound->round->minutesLimit,
            $message->deviceId,
        );
        $this->runRepository->save($run);
        // Whether they are filming is read again - after the commit
        $this->messageBus->dispatch(new SignalAdvanceRunMoved($run->id->toString()), [new DispatchAfterCurrentBusStamp()]);

        return $run;
    }
}
