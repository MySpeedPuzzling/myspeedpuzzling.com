<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\OnlineStageSettings;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingLocked;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingNotOffered;
use SpeedPuzzling\Web\Exceptions\OnlineCameraModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineExtraTimeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Value\LoungeOpens;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\StageSwitches;

/**
 * The rules of turning online timing on for a round and of changing its settings (docs/features/online-competitions/) -
 * one copy for one round (EnableOnlineRoundHandler, UpdateOnlineRoundSettingsHandler) and for a season of them
 * (SetUpOnlineTimingForRoundsHandler). It reads nothing per round, so 144 rounds cost their inserts only; the caller holds
 * the event's participants lock and gives the personal links.
 */
readonly final class OnlineRoundSetUp
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineVenueRepository $onlineVenueRepository,
        private OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
    ) {
    }

    /**
     * Whether the organisation of an event (an edition's: its series') has an online venue, open or not - it is opened on
     * the day, the rounds are set up weeks before
     */
    public function hasVenue(null|Organization $organization): bool
    {
        return $organization !== null && $this->onlineVenueRepository->findOfOrganization($organization->id->toString()) !== null;
    }

    /**
     * The presets of an event whose online timing is turned on for the first time - called before its first round's turnOn().
     * An event that has an online round (`$hasOnlineRounds`), or has chosen (`$hasStageSettings` for the stage's switches), keeps
     * what it has.
     */
    public function presetEvent(Competition $competition, bool $hasOnlineRounds, bool $hasStageSettings, Player $by, DateTimeImmutable $now): void
    {
        if ($hasOnlineRounds) {
            return;
        }

        if ($competition->onlineLoungeOpens === null) {
            $competition->changeLoungeOpens(LoungeOpens::Finished);
        }

        // "Screen share on the stage": only a host can share, so it is there when they need it
        if ($hasStageSettings === false) {
            $stage = new OnlineStageSettings(Uuid::uuid7(), $competition, $now);
            $stage->change(new StageSwitches(stageScreenShare: true), $by, $now);
            $this->onlineStageSettingsRepository->save($stage);
        }
    }

    /**
     * For a round that has none yet: the simple timer with automatic confirmation (join-link.md D3, D4 - the camera stays
     * one switch away; the database default `required` / `review` keeps the older rounds); a round of an organisation with
     * a venue publishes its results by itself and takes unofficial results for VENUE_UNOFFICIAL_DAYS after its end
     * (venue-parts.md §2 "Publishing", §5)
     *
     * @throws OnlineTimingNotAvailable
     */
    public function turnOn(CompetitionRound $round, bool $hasVenue, Player $by, DateTimeImmutable $now): OnlineRound
    {
        $availability = OnlineTimingAvailability::ofRound($round);

        if ($availability->isAvailable() === false) {
            throw new OnlineTimingNotAvailable($availability);
        }

        $onlineRound = new OnlineRound(id: Uuid::uuid7(), round: $round, enabledAt: $now, enabledBy: $by);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);

        if ($hasVenue) {
            $onlineRound->changePublishing(true);
            $onlineRound->changeUnofficialDays(OnlineRound::VENUE_UNOFFICIAL_DAYS);
        }

        $this->onlineRoundRepository->save($onlineRound);

        return $onlineRound;
    }

    /**
     * @return bool whom a participant may meet changed (venue.md §2.7) - the caller tells the event's open pages
     *              (SignalOnlineEventPeopleChanged), once however many of its rounds changed
     *
     * @throws OnlineDetectionModeLocked
     * @throws OnlineCameraModeLocked
     * @throws OnlineExtraTimeLocked
     * @throws OnlineCallsWhilePuzzlingLocked
     */
    public function changeSettings(OnlineRound $onlineRound, UpdateOnlineRoundSettings $settings, DateTimeImmutable $now): bool
    {
        // Checked before anything changes - a refused change leaves the entity as it was
        if ($settings->cameraMode !== null && $settings->cameraMode !== $onlineRound->cameraMode && $onlineRound->cameraModeLockedAt($now)) {
            throw new OnlineCameraModeLocked();
        }

        // The simple timer has no detection - its forced `off` is no change asked for
        if ($onlineRound->usesCamera() && $settings->detectionMode !== $onlineRound->detectionMode && $onlineRound->detectionModeLockedAt($now)) {
            throw new OnlineDetectionModeLocked();
        }

        // Extra time (extra-time.md): fixed from the start like the camera mode - the same value is no change
        $extraMinutes = $settings->extraMinutes === 0 ? null : $settings->extraMinutes;

        if ($settings->extraMinutes !== null && $extraMinutes !== $onlineRound->extraMinutes && $onlineRound->extraTimeLockedAt($now)) {
            throw new OnlineExtraTimeLocked();
        }

        if ($settings->callsWhilePuzzling !== null && !in_array($settings->callsWhilePuzzling, OnlineCallsWhilePuzzling::offered(), true)) {
            throw new OnlineCallsWhilePuzzlingNotOffered();
        }

        if ($settings->callsWhilePuzzling !== null && $onlineRound->mayChangeCallsWhilePuzzlingTo($settings->callsWhilePuzzling, $now) === false) {
            throw new OnlineCallsWhilePuzzlingLocked();
        }

        $switchedToAutomatic = $settings->confirmation === OnlineConfirmation::Automatic && $onlineRound->confirmsAutomatically() === false;
        $publishedItselfBefore = $onlineRound->publishesItselfNow();
        $whoMeetsWhom = self::whoMeetsWhom($onlineRound);

        $onlineRound->changeSettings(
            detectionMode: $settings->detectionMode,
            videoEnabled: $settings->videoEnabled,
            participantsSeeEachOther: $settings->participantsSeeEachOther,
            studioEnabled: $settings->studioEnabled,
            recordingEnabled: $settings->recordingEnabled,
            unfinishedMeasure: $settings->unfinishedMeasure,
            missingPieceRule: $settings->missingPieceRule,
            cameraMode: $settings->cameraMode,
            confirmation: $settings->confirmation,
        );

        if ($settings->publishesItself !== null) {
            $onlineRound->changePublishing($settings->publishesItself);
        }

        if ($settings->unofficialDays !== null) {
            $onlineRound->changeUnofficialDays($settings->unofficialDays);
        }

        if ($settings->extraMinutes !== null) {
            $onlineRound->changeExtraTime($extraMinutes);
        }

        if ($settings->callsWhilePuzzling !== null) {
            $onlineRound->changeCallsWhilePuzzling($settings->callsWhilePuzzling, $now);
        }

        // Never locked: the step is informative, a page that never tapped it gets ready by itself (ready-step.md)
        if ($settings->asksReady !== null) {
            $onlineRound->changeReadyStep($settings->asksReady);
        }

        if ($switchedToAutomatic) {
            // Its publishing by itself too, when that is on
            $this->onlineRoundEndSafetyNet->plan($onlineRound, $now);
        } elseif ($publishedItselfBefore === false && $onlineRound->publishesItselfNow()) {
            // Turned on after the round's clock was set (after its end too): the first ask (venue-parts.md §2)
            $this->onlineRoundEndSafetyNet->planPublishing($onlineRound, $now);
        }

        return $whoMeetsWhom !== self::whoMeetsWhom($onlineRound);
    }

    /**
     * @return array{bool, bool, bool, OnlineCallsWhilePuzzling}
     */
    private static function whoMeetsWhom(OnlineRound $onlineRound): array
    {
        return [$onlineRound->videoEnabled, $onlineRound->participantsSeeEachOther, $onlineRound->studioEnabled, $onlineRound->callsWhilePuzzling];
    }
}
