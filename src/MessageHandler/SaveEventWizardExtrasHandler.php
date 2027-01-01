<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionDisplayLimitReached;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\EventWizardExtraRefused;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionStanding;
use SpeedPuzzling\Web\Exceptions\InvalidTableLabels;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Exceptions\TableLabelsRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Message\SaveEventWizardExtras;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Value\CompetitionRefereeAddition;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * Every row's message runs nested in this handler's transaction (each in its own savepoint), like
 * SetUpEventWizardRoundHandler: a refused row rolls back every row before it. A refusal the page explains comes out as
 * EventWizardExtraRefused naming its row.
 */
#[AsMessageHandler]
readonly final class SaveEventWizardExtrasHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private OnlineRoundRepository $onlineRoundRepository,
    ) {
    }

    /**
     * @return list<CompetitionRefereeAddition> the outcome of every judge added, in order
     * @throws EventWizardExtraRefused
     */
    public function __invoke(SaveEventWizardExtras $message): array
    {
        if ($message->registration !== null) {
            try {
                $this->messageBus->dispatch($message->registration);
            } catch (Throwable $failure) {
                $refusal = EventWizardRefusal::find($failure, WholeTeamsRegistered::class);

                throw $refusal !== null ? new EventWizardExtraRefused('registration', $refusal) : $failure;
            }
        }

        if ($message->links !== null) {
            $this->messageBus->dispatch($message->links);
        }

        foreach ($message->removeReferees as $remove) {
            $this->messageBus->dispatch($remove);
        }

        $outcomes = [];

        foreach ($message->addReferees as $add) {
            $outcome = $this->messageBus->dispatch($add)->last(HandledStamp::class)?->getResult();
            assert($outcome instanceof CompetitionRefereeAddition);
            $outcomes[] = $outcome;
        }

        if ($message->competitorPages !== null) {
            $this->messageBus->dispatch($message->competitorPages);
        }

        try {
            $this->onlineTiming($message);
        } catch (Throwable $failure) {
            $refusal = EventWizardRefusal::find($failure, OnlineTimingNotAvailable::class)
                ?? EventWizardRefusal::find($failure, OnlineCameraModeLocked::class)
                ?? EventWizardRefusal::find($failure, OnlineRoundNotFound::class)
                ?? EventWizardRefusal::find($failure, CompetitionRoundNotFound::class);

            throw $refusal !== null ? new EventWizardExtraRefused('onlineTiming', $refusal) : $failure;
        }

        foreach ($message->displays as $row => $display) {
            try {
                $this->messageBus->dispatch($display);
            } catch (Throwable $failure) {
                $refusal = EventWizardRefusal::find($failure, CompetitionDisplayLimitReached::class);

                throw $refusal !== null ? new EventWizardExtraRefused($row, $refusal) : $failure;
            }
        }

        foreach ($message->standings as $standing) {
            try {
                $this->messageBus->dispatch($standing);
            } catch (Throwable $failure) {
                $refusal = EventWizardRefusal::find($failure, InvalidCompetitionStanding::class);

                throw $refusal !== null ? new EventWizardExtraRefused('standings', $refusal) : $failure;
            }
        }

        foreach ($message->tableLabels as $tableLabels) {
            try {
                $this->messageBus->dispatch($tableLabels);
            } catch (Throwable $failure) {
                $refusal = EventWizardRefusal::find($failure, TableLabelsRefused::class) ?? EventWizardRefusal::find($failure, InvalidTableLabels::class);

                throw $refusal !== null ? new EventWizardExtraRefused('tableNames', $refusal) : $failure;
            }
        }

        return $outcomes;
    }

    /**
     * "Online timing" (join-link.md §3.6): the rounds turned on (the simple timer, recorded automatically), the camera
     * when chosen (confirmed in the review - every other setting of the round as EnableOnlineRound made it), then the
     * join link
     */
    private function onlineTiming(SaveEventWizardExtras $message): void
    {
        foreach ($message->enableOnlineRounds as $enable) {
            $this->messageBus->dispatch($enable);

            $cameraMode = $message->onlineCameraMode ?? OnlineCameraMode::None;
            $confirmation = $message->onlineConfirmation ?? ($cameraMode === OnlineCameraMode::Required ? OnlineConfirmation::Review : OnlineConfirmation::Automatic);

            // What EnableOnlineRound gives a new round
            if ($cameraMode === OnlineCameraMode::None && $confirmation === OnlineConfirmation::Automatic && $message->onlineAsksReady) {
                continue;
            }

            $onlineRound = $this->onlineRoundRepository->ofRound($enable->roundId) ?? throw new OnlineRoundNotFound();
            $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
                roundId: $enable->roundId,
                detectionMode: $onlineRound->detectionMode,
                // A round without the camera has no live video (OnlineRound::changeSettings())
                videoEnabled: $message->onlineVideo,
                participantsSeeEachOther: $message->onlineVideo && $message->onlineSeeEachOther,
                studioEnabled: $onlineRound->studioEnabled,
                recordingEnabled: $onlineRound->recordingEnabled,
                unfinishedMeasure: $onlineRound->unfinishedMeasure,
                missingPieceRule: $onlineRound->missingPieceRule,
                cameraMode: $cameraMode,
                confirmation: $confirmation,
                asksReady: $message->onlineAsksReady,
            ));
        }

        if ($message->enableOnlineJoin !== null) {
            $this->messageBus->dispatch($message->enableOnlineJoin);
        }
    }
}
