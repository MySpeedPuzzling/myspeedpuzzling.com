<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The settings of a round's online timing the organiser chooses on its "Online timing" page (online_round_settings,
 * docs/features/online-competitions/). Live video and participants seeing each other are in the form only while a
 * media server is configured (LiveVideoSettings, contract phase-1b.md §2) - without one they keep their values. The studio
 * and recording are not in the form and keep theirs. How people take part (the camera on the puzzle or the simple timer)
 * and whether taps are recorded automatically: docs/features/online-competitions/join-link.md §3.1, §3.2.
 */
final class OnlineRoundSettingsFormData
{
    // What "Extra time after the limit" proposes once switched on
    public const int DEFAULT_EXTRA_MINUTES = 10;

    #[Assert\NotNull]
    public null|OnlineCameraMode $cameraMode = null;

    #[Assert\NotNull]
    public null|OnlineConfirmation $confirmation = null;

    #[Assert\NotNull]
    public null|OnlineDetectionMode $detectionMode = null;

    #[Assert\NotNull]
    public null|OnlineUnfinishedMeasure $unfinishedMeasure = null;

    #[Assert\NotNull]
    public null|OnlineMissingPieceRule $missingPieceRule = null;

    public bool $videoEnabled = false;

    public bool $participantsSeeEachOther = false;

    // The others' cameras while people puzzle (call-while-puzzling.md) - null: the page had no such field, the round's stays
    public null|OnlineCallsWhilePuzzling $callsWhilePuzzling = null;

    // The round publishes its results by itself at the end (venue-parts.md §2 "Publishing")
    public bool $publishesItself = false;

    // "Ask puzzlers to tap I'm ready" (ready-step.md) - on for every new round
    public bool $asksReady = true;

    // "Allow late times" (venue-parts.md §5 "As built: late times") - No stores 0 days, lateTimeDays()
    public bool $allowsLateTimes = false;

    // For how many days after the round late times are taken while allowed - the days field keeps a number when No
    // (OnlineRound::VENUE_UNOFFICIAL_DAYS), so Yes never starts from 0
    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: OnlineRound::MAX_UNOFFICIAL_DAYS)]
    public null|int $unofficialDays = OnlineRound::VENUE_UNOFFICIAL_DAYS;

    // "Extra time after the limit" (docs/features/online-competitions/extra-time.md) - off stores null, extraTimeMinutes()
    public bool $givesExtraTime = false;

    // Up to how many minutes after the limit while on - the field keeps a number when off (DEFAULT_EXTRA_MINUTES), so on
    // never starts from 0
    #[Assert\NotNull]
    #[Assert\Range(min: 1, max: OnlineRound::MAX_EXTRA_MINUTES)]
    public null|int $extraMinutes = self::DEFAULT_EXTRA_MINUTES;

    /**
     * What is proposed for rounds without online timing yet: as EnableOnlineRound sets a new round up, only that an
     * organisation with an online venue gets the camera with automatic results, live video and "Participants see each
     * other" - the lounge's puzzle wall needs it (venue-parts.md "As built: season"; Jan, 2026-12-20: on by default for an
     * event with a lounge, the organiser unticks it; every puzzler of such a round reads it on Get ready). Live video counts
     * only where the server has it - who writes the proposal asks LiveVideoSettings
     */
    public static function proposed(bool $hasVenue): self
    {
        $data = new self();
        $data->cameraMode = $hasVenue ? OnlineCameraMode::Required : OnlineCameraMode::None;
        $data->confirmation = OnlineConfirmation::Automatic;
        $data->detectionMode = OnlineDetectionMode::Off;
        $data->unfinishedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $data->missingPieceRule = OnlineMissingPieceRule::CompleteRequired;
        $data->videoEnabled = $hasVenue;
        $data->participantsSeeEachOther = $hasVenue;
        $data->publishesItself = $hasVenue;
        $data->allowsLateTimes = $hasVenue;
        $data->unofficialDays = OnlineRound::VENUE_UNOFFICIAL_DAYS;

        return $data;
    }

    /**
     * What `online_round.unofficial_days` stores: the days while late times are allowed, 0 = No
     */
    public function lateTimeDays(): int
    {
        return $this->allowsLateTimes ? $this->unofficialDays ?? 0 : 0;
    }

    /**
     * What UpdateOnlineRoundSettings::$extraMinutes takes: the minutes while on, 0 = off
     */
    public function extraTimeMinutes(): int
    {
        return $this->givesExtraTime ? $this->extraMinutes ?? 0 : 0;
    }

    public static function fromOnlineRound(OnlineRound $onlineRound): self
    {
        $data = new self();
        $data->cameraMode = $onlineRound->cameraMode;
        $data->confirmation = $onlineRound->confirmation;
        $data->detectionMode = $onlineRound->detectionMode;
        $data->unfinishedMeasure = $onlineRound->unfinishedMeasure;
        $data->missingPieceRule = $onlineRound->missingPieceRule;
        $data->videoEnabled = $onlineRound->videoEnabled;
        $data->participantsSeeEachOther = $onlineRound->participantsSeeEachOther;
        $data->callsWhilePuzzling = $onlineRound->callsWhilePuzzling->asShown();
        $data->publishesItself = $onlineRound->publishesItself;
        $data->asksReady = $onlineRound->asksReady;
        $data->allowsLateTimes = $onlineRound->unofficialDays > 0;
        $data->unofficialDays = $onlineRound->unofficialDays > 0 ? $onlineRound->unofficialDays : OnlineRound::VENUE_UNOFFICIAL_DAYS;
        $data->givesExtraTime = $onlineRound->extraMinutes !== null;
        $data->extraMinutes = $onlineRound->extraMinutes ?? self::DEFAULT_EXTRA_MINUTES;

        return $data;
    }
}
