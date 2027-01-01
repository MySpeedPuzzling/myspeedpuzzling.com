<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Query\GetCompetitionReferees;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\CompetitionDisplayOverview;
use SpeedPuzzling\Web\Results\CompetitionRoundForManagement;
use SpeedPuzzling\Web\Results\EventWizardExtrasState;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSetUp;
use SpeedPuzzling\Web\Value\DisplayKind;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * Reads what an event has of the Extras step's features (W-creation-wizard-research.md §3.8) - for the step and for
 * Review. Organiser tooling: the caller checked COMPETITION_EDIT; $toolkit = COMPETITION_TOOLKIT_MANAGE (the toolkit's
 * own data is read only then).
 */
readonly final class EventWizardExtras
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private GetCompetitionReferees $getCompetitionReferees,
        private GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private GetCompetitionDisplays $getCompetitionDisplays,
        private GetCompetitionStandings $getCompetitionStandings,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineRoundSetUp $onlineRoundSetUp,
        private LiveVideoSettings $liveVideoSettings,
    ) {
    }

    public function of(string $competitionId, bool $toolkit): EventWizardExtrasState
    {
        $competition = $this->competitionRepository->get($competitionId);
        $rounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);
        $displays = $toolkit ? $this->getCompetitionDisplays->ofCompetition($competitionId) : [];
        $countKind = static fn (DisplayKind $kind): int => count(array_filter($displays, static fn (CompetitionDisplayOverview $display): bool => $display->kind === $kind));

        // The registration page's zone: the saved one, else of the event's rounds, else of its country
        $timezone = TimezoneIdentifier::known($competition->registrationTimezone)
            ?? ($rounds !== [] ? $rounds[array_key_last($rounds)]->timezone : $competition->registrationZone());

        // Table names (spws-wizard.md package D): the rounds using table numbers per category, and the first round of each
        // category whose tables have names
        $tableRoundIds = [];
        $namedTableRounds = [];
        foreach ($rounds as $round) {
            if ($round->tableNumbersOff) {
                continue;
            }

            $tableRoundIds[$round->category->value][] = $round->id;

            if ($round->tableLabelsCount > 0 && isset($namedTableRounds[$round->category->value]) === false) {
                $namedTableRounds[$round->category->value] = $round;
            }
        }

        // Online timing (join-link.md §3.6): only an online event is asked - an event in person reads nothing more
        $isOnline = EventIsOnline::of($competition);
        $onlineTimingRoundIds = [];
        $onlineRounds = [];

        if ($isOnline) {
            foreach ($rounds as $round) {
                if (OnlineTimingAvailability::of(true, $round->category, $round->puzzleFormat, $round->minutesLimit !== null)->isAvailable()) {
                    $onlineTimingRoundIds[] = $round->id;
                }
            }

            $onlineRounds = $this->onlineRoundRepository->ofCompetition($competitionId);
        }

        // By start - the round "Manage" opens
        $firstOnlineRound = $onlineRounds[0] ?? null;

        return new EventWizardExtrasState(
            competitionId: $competition->id->toString(),
            isOnline: $isOnline,
            registrationManaged: $competition->registrationManaged,
            capacity: $competition->capacity,
            registrationOpensAt: $competition->registrationOpensAt,
            registrationClosesAt: $competition->registrationClosesAt,
            registrationTimezone: $timezone,
            entryFeeText: $competition->entryFeeText,
            paymentInstructions: $competition->paymentInstructions,
            registrationLink: $competition->registrationLink,
            resultsLink: $competition->resultsLink,
            referees: $this->getCompetitionReferees->ofCompetition($competitionId),
            competitorPageSettings: $competition->competitorPageSettings(),
            screensCount: $countKind(DisplayKind::Screen),
            overlaysCount: $countKind(DisplayKind::Overlay),
            standingsCount: $toolkit && count($rounds) >= 2 ? count($this->getCompetitionStandings->ofCompetition($competitionId)) : 0,
            roundsCount: count($rounds),
            toolkit: $toolkit,
            tableRoundIds: $tableRoundIds,
            namedTableRounds: array_values($namedTableRounds),
            onlineTimingRoundIds: $onlineTimingRoundIds,
            onlineRoundsCount: count($onlineRounds),
            firstOnlineRoundId: $firstOnlineRound?->round->id->toString(),
            onlineCameraMode: $firstOnlineRound?->cameraMode,
            onlineJoinLinkOn: $competition->onlineJoinToken !== null,
            hasVenue: $isOnline && $this->onlineRoundSetUp->hasVenue($competition->organization ?? $competition->series?->organization),
            liveVideoAvailable: $this->liveVideoSettings->isAvailable(),
            onlineVideoOn: $firstOnlineRound !== null && $firstOnlineRound->videoEnabled && $this->liveVideoSettings->isAvailable(),
            mayRegisterWholeTeams: $isOnline === false && array_any($rounds, static fn (CompetitionRoundForManagement $round): bool => $round->category !== RoundCategory::Solo),
        );
    }
}
