<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceEvent;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Message\RecordAdvanceRunEvents;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineEventInput;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Every event once, by the phone's id, with the server's moment of receipt beside the phone's own - what makes a Done late
 * (OnlineAdvanceOutcome). After the sending only uploads are still reported; a decided run takes nothing.
 */
#[AsMessageHandler]
readonly final class RecordAdvanceRunEventsHandler
{
    public const string CLOSED = 'run_closed';

    private const array TAKEN_WHILE_RUNNING = [
        OnlineEventType::CountdownSeen,
        OnlineEventType::StartSeen,
        OnlineEventType::FinishButton,
        OnlineEventType::FinishButtonUndone,
        OnlineEventType::FinishButtonContinued,
        OnlineEventType::CameraLost,
        OnlineEventType::CameraBack,
        OnlineEventType::PageHidden,
        OnlineEventType::PageVisible,
        OnlineEventType::PageReloaded,
        OnlineEventType::NetworkOffline,
        OnlineEventType::NetworkOnline,
        OnlineEventType::TimeUpPieces,
    ];

    // What the result is made of - Done, its undo, "Keep puzzling", the pieces, a picture that arrived: never refused because
    // the page flickered too often before. They have as much room again, for a client gone mad
    private const array THE_RESULT = [
        OnlineEventType::FinishButton,
        OnlineEventType::FinishButtonUndone,
        OnlineEventType::FinishButtonContinued,
        OnlineEventType::TimeUpPieces,
        OnlineEventType::MediaUploaded,
    ];

    public function __construct(
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private OnlineEntryMediaRepository $mediaRepository,
        private CompetitionParticipantRepository $participantRepository,
        private AdvanceSolving $advanceSolving,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{acks: list<string>, refused: list<array{id: null|string, reason: string}>}
     *
     * @throws OnlineAdvanceRunNotFound
     */
    public function __invoke(RecordAdvanceRunEvents $message): array
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $run = $this->ownRun($message, $participant);
        $receivedAtMs = RoundClock::milliseconds($this->clock->now());
        $count = $this->eventRepository->countOfRun($run->id->toString());
        $acks = [];
        $refused = [];
        $seen = [];

        foreach ($message->events as $event) {
            $input = OnlineEventInput::read($event, $message->roundId);

            if (is_array($input)) {
                $refused[] = $input;

                continue;
            }

            if (isset($seen[$input->id])) {
                continue;
            }

            $seen[$input->id] = true;
            $stored = $this->eventRepository->find($input->id);

            if ($stored !== null) {
                // Sent again: told so - but never about somebody else's event
                if ($stored->run->id->equals($run->id)) {
                    $acks[] = $input->id;
                } else {
                    $refused[] = ['id' => $input->id, 'reason' => OnlineEventInput::INVALID_FIELDS];
                }

                continue;
            }

            $reason = $this->refusal($run, $input, $count);
            $media = null;

            if ($reason === null && $input->type === OnlineEventType::MediaUploaded) {
                $media = $this->mediaOf($run, $input->mediaId());

                if ($media === null || $input->manifestFitsIn($media->declaredBytes) === false) {
                    $reason = OnlineEventInput::INVALID_FIELDS;
                }
            }

            if ($reason !== null) {
                $refused[] = ['id' => $input->id, 'reason' => $reason];

                continue;
            }

            $this->eventRepository->save(new OnlineAdvanceEvent(
                id: Uuid::fromString($input->id),
                run: $run,
                deviceId: $message->deviceId,
                type: $input->type,
                clientMs: $input->clientMs,
                receivedAtMs: $receivedAtMs,
                payload: $input->data,
            ));
            $acks[] = $input->id;
            $count++;

            if ($media !== null) {
                $media->markUploaded($input->clientMs, $input->manifest());
                // After the commit: the check must find the row as stored
                $this->messageBus->dispatch(new VerifyOnlineMedia($media->id->toString()), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        return ['acks' => $acks, 'refused' => $refused];
    }

    /**
     * Also an earlier run of the same entry: a phone that was offline may tell of it after a host gave another try
     *
     * @throws OnlineAdvanceRunNotFound
     */
    private function ownRun(RecordAdvanceRunEvents $message, CompetitionParticipant $participant): OnlineAdvanceRun
    {
        $run = $this->runRepository->getToChange($message->roundId, $message->runId);
        $latest = $this->advanceSolving->runOf($message->roundId, $participant);

        if ($latest === null || $latest->onlineEntry->id->equals($run->onlineEntry->id) === false) {
            throw new OnlineAdvanceRunNotFound();
        }

        return $run;
    }

    private function refusal(OnlineAdvanceRun $run, OnlineEventInput $input, int $count): null|string
    {
        if ($count >= OnlineEntryQuota::MAX_EVENTS_PER_ENTRY * (in_array($input->type, self::THE_RESULT, true) ? 2 : 1)) {
            return 'too_many_events';
        }

        if ($input->type === OnlineEventType::MediaUploaded) {
            return $run->status->isDecided() ? self::CLOSED : null;
        }

        // "I agree that I am filmed" - before the box is shown
        if ($input->type === OnlineEventType::ConsentGiven) {
            return $run->status === OnlineAdvanceRunStatus::Prepared ? null : self::CLOSED;
        }

        if (in_array($input->type, self::TAKEN_WHILE_RUNNING, true) === false) {
            return OnlineEventInput::UNKNOWN_TYPE;
        }

        return $run->status === OnlineAdvanceRunStatus::Running ? null : self::CLOSED;
    }

    private function mediaOf(OnlineAdvanceRun $run, null|string $mediaId): null|OnlineEntryMedia
    {
        if ($mediaId === null) {
            return null;
        }

        try {
            $media = $this->mediaRepository->get($mediaId);
        } catch (OnlineEntryMediaNotFound) {
            return null;
        }

        return $media->advanceRun?->id->equals($run->id) === true ? $media : null;
    }
}
