<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\EndStudioGuest;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use SpeedPuzzling\Web\Results\EndedStudioGuest;
use SpeedPuzzling\Web\Services\LiveKit\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsMessageHandler]
readonly final class SignalAdvanceRunMovedHandler
{
    public function __construct(
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private GetEventsOfAdvanceRun $getEventsOfAdvanceRun,
        private LoungeDays $loungeDays,
        private StudioLiveUpdates $studioLiveUpdates,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SignalAdvanceRunMoved $message): void
    {
        try {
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

            foreach ($this->getEventsOfAdvanceRun->loungeCamerasOn($message->runId) as $camera) {
                // Under the lounge's lock: a "Camera on" of the same moment is either refused or turned off here
                $hidden = $this->resultOf($this->messageBus->dispatch(new HideLoungeCamera($camera['competition_id'], $camera['scope'], $camera['participant_id'])));

                if ($hidden === true && $this->loungeDays->ofScope($camera['competition_id'], $camera['scope'])?->isOpenAt($now) === true) {
                    $tell[] = $camera['competition_id'];
                }
            }

            foreach ($this->getEventsOfAdvanceRun->studioInvitesOpen($message->runId) as $inviteId) {
                $ended = $this->resultOf($this->messageBus->dispatch(new EndStudioGuest($inviteId, actingPlayerId: null)));
                assert($ended instanceof EndedStudioGuest);
                $this->studioLiveUpdates->ended($ended->invite, $ended->wasOnAir);
            }

            foreach (array_unique($tell) as $competitionId) {
                $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The lounges were not told that somebody began or ended a recording', ['exception' => $e]);
        }
    }

    private function resultOf(Envelope $envelope): mixed
    {
        return $envelope->last(HandledStamp::class)?->getResult();
    }
}
