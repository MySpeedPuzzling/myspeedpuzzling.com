<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Message\SendAdvanceRun;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRecordingNotifications;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class SendAdvanceRunHandler
{
    // The last pictures' uploads are checked before the video is asked for
    public const int RENDER_AFTER_MS = 60_000;

    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineAdvanceEventRepository $eventRepository,
        private AdvanceSolving $advanceSolving,
        private OnlineAdvanceRunRepository $runRepository,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private AdvanceRecordingNotifications $notifications,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(SendAdvanceRun $message): OnlineAdvanceRun
    {
        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $runs = $this->advanceSolving->runsOf($message->roundId, $participant);
        $run = array_find($runs, static fn (OnlineAdvanceRun $one): bool => $one->id->toString() === strtolower($message->runId)) ?? throw new OnlineAdvanceRunNotFound();

        // Another try was begun after it: this one counts no more - the page says so
        if ($run !== $runs[0]) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::REPLACED);
        }

        // Another request of theirs may have moved it on while this one waited
        $run = $this->runRepository->getToChange($message->roundId, $run->id->toString());

        if ($run->status === OnlineAdvanceRunStatus::Sent) {
            return $run;
        }

        if ($run->status !== OnlineAdvanceRunStatus::Running || $run->startedAtMs === null) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NOT_RUNNING);
        }

        $startedAtMs = $run->startedAtMs;
        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $outcome = OnlineAdvanceOutcome::of($run, $this->eventRepository->ofRun($run->id->toString()));

        if ($outcome->finish === null) {
            if ($run->hasRunOut($nowMs) === false) {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_DONE);
            }

            if ($outcome->pieces === null) {
                throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_PIECES);
            }
        } elseif ($outcome->isSettled($nowMs) === false) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::UNDO_OPEN);
        }

        $note = trim($message->note ?? '');
        $run->send(
            finishedAtMs: $outcome->finish?->momentMs,
            pieces: $outcome->finish === null ? $outcome->pieces : null,
            measure: $outcome->finish === null ? $outcome->measure ?? OnlineUnfinishedMeasure::PiecesLeft : null,
            note: $note === '' ? null : mb_substr($note, 0, OnlineAdvanceRun::NOTE_MAX_LENGTH),
            now: $now,
        );

        if ($message->firstTry !== null) {
            $run->answerFirstTry($message->firstTry);
        }

        $this->notifications->sent($run, $now);
        // Whether they are filming is read again - after the commit
        $this->messageBus->dispatch(new SignalAdvanceRunMoved($run->id->toString()), [new DispatchAfterCurrentBusStamp()]);

        // The video the person may keep and the host looks at first; without one the pictures stand for themselves
        if ($this->onlineTimelapseSettings->isOn()) {
            $this->messageBus->dispatch(
                new RenderOnlineTimelapse($run->onlineEntry->id->toString(), $startedAtMs),
                [new DelayStamp(self::RENDER_AFTER_MS), new DispatchAfterCurrentBusStamp()],
            );
        }

        return $run;
    }
}
