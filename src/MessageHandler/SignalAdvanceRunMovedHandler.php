<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\EndStudioGuest;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\EndedStudioGuest;
use SpeedPuzzling\Web\Services\LiveVideo\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

#[AsMessageHandler]
readonly final class SignalAdvanceRunMovedHandler
{
    public function __construct(
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private GetEventsOfAdvanceRun $getEventsOfAdvanceRun,
        private AdvanceCamera $advanceCamera,
        private LoungeDays $loungeDays,
        private StudioLiveUpdates $studioLiveUpdates,
        private CompetitionRoundRepository $competitionRoundRepository,
        private StageGuestActs $stageGuestActs,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SignalAdvanceRunMoved $message): void
    {
        try {
            $this->handle($message);
        } catch (\Throwable $e) {
            if ($message->again) {
                // On the queue: Messenger tries again, then it is in the failed queue
                throw $e;
            }

            $this->again($message, $e);
        }
    }

    private function handle(SignalAdvanceRunMoved $message): void
    {
        $now = $this->clock->now();
        $events = $this->getEventsOfAdvanceRun->of($message->runId, $now);

        foreach (array_keys($events) as $competitionId) {
            // The lounge names its generation too (LoungeVenue): nobody is given what was true a moment ago
            $this->onlinePeopleDirectory->forget($competitionId);
        }

        if ($message->cameraGoes === false) {
            return;
        }

        $tell = array_keys(array_filter($events));
        $failed = null;

        foreach ($this->getEventsOfAdvanceRun->loungeCamerasOn($message->runId) as $camera) {
            if ($this->advanceCamera->staysOffNowFor($camera['participant_id']) === null) {
                continue;
            }

            try {
                // Under the lounge's lock: a "Camera on" of the same moment is either refused or turned off here
                $hidden = $this->resultOf($this->messageBus->dispatch(new HideLoungeCamera($camera['competition_id'], $camera['scope'], $camera['participant_id'], solvedInAdvance: true)));
            } catch (\Throwable $e) {
                // One lounge that does not answer keeps nobody else's camera on
                $failed ??= $e;

                continue;
            }

            if ($hidden === true && $this->loungeDays->ofScope($camera['competition_id'], $camera['scope'])?->isOpenAt($now) === true) {
                $tell[] = $camera['competition_id'];
            }
        }

        foreach ($this->getEventsOfAdvanceRun->studioInvitesOpen($message->runId) as $inviteId => $participantId) {
            if ($this->advanceCamera->staysOffNowFor($participantId) === null) {
                continue;
            }

            try {
                $ended = $this->resultOf($this->messageBus->dispatch(new EndStudioGuest($inviteId, actingPlayerId: null)));
                assert($ended instanceof EndedStudioGuest);
                $this->studioLiveUpdates->ended($ended->invite, $ended->wasOnAir);
            } catch (\Throwable $e) {
                $failed ??= $e;
            }
        }

        // On a stage (venue-parts.md §3 "As built: E2"): they leave it as by a host's "Thank you" - off the spotlight, the
        // voice and the lounge camera the stage gave them taken back. Nobody solving stands on a stage
        foreach ($this->getEventsOfAdvanceRun->stageInvitesOpen($message->runId) as $invite) {
            if ($this->advanceCamera->staysOffNowFor($invite['participant_id']) === null) {
                continue;
            }

            try {
                $round = $this->competitionRoundRepository->get($invite['round_id']);
                $day = $this->loungeDays->ofScope($invite['competition_id'], LiveVideoScope::hall($round)->value);

                // No lounge day of that scope (the round moved to another event): no stage of the invitation to leave
                if ($day !== null) {
                    $this->stageGuestActs->thank($day, $invite['id'], hostPlayerId: null);
                }
            } catch (\Throwable $e) {
                $failed ??= $e;
            }
        }

        foreach (array_unique($tell) as $competitionId) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId, camerasToo: false));
        }

        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * The change itself is committed and the rule hides the camera already - but it has to go off for good
     */
    private function again(SignalAdvanceRunMoved $message, \Throwable $failure): void
    {
        try {
            $this->messageBus->dispatch(new SignalAdvanceRunMoved($message->runId, $message->cameraGoes, again: true), [new TransportNamesStamp(['async'])]);
            $this->logger->info('A solve in advance: the lounges were not told, tried again on the queue', ['run_id' => $message->runId, 'exception' => $failure]);
        } catch (\Throwable $e) {
            $this->logger->error('A solve in advance: a camera that must be off may come back by itself when the round ends', ['run_id' => $message->runId, 'exception' => $e]);
        }
    }

    private function resultOf(Envelope $envelope): mixed
    {
        return $envelope->last(HandledStamp::class)?->getResult();
    }
}
