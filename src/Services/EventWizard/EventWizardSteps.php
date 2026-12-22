<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use SpeedPuzzling\Web\Results\EventWizardProgress;
use SpeedPuzzling\Web\Results\EventWizardSeriesState;
use SpeedPuzzling\Web\Results\EventWizardState;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardPath;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;

/**
 * The one place that knows the steps of the event creation wizard's paths and when a step is done
 * (W-creation-wizard-research.md §3.2, §4 "Resume needs no storage"). A step is done when the draft holds what it asks:
 *
 * - Basics: the draft exists (it is created by Basics);
 * - Puzzle (one round): the round has a puzzle - "Decide later" leaves it not done, so resuming comes back to it;
 * - Extras: one of its features is on (EventWizardState::$extrasOn - every row the step writes: registration, links,
 *   referees, competitor pages / QR tags, displays, online timing, standings, table names) - nothing switched on leaves
 *   it not done, so resuming shows it once more (one click: "Continue");
 * - Structure (several rounds): the draft has its rounds (two or more - "not sure yet" leaves it not done);
 * - Puzzles (several rounds): every round has a puzzle - a row left for later resumes there;
 * - Review: never - publishing ends the wizard.
 *
 * The calendar path ("Something else") has Basics and Review only.
 *
 * The series path (W3) works on a draft series (ofSeries()): Basics done once it exists, Dates once it has an edition.
 * An edition itself is not set up in the wizard - of() gives it no steps (its edit page).
 *
 * A later step (W3 Dates, W5 Structure/Puzzles, W6 Extras) adds its case to EventWizardStep, its place to
 * EventWizardPath::steps() and its "done" rule to done() below.
 */
readonly final class EventWizardSteps
{
    /**
     * Before the draft exists: a new event's Basics on the chosen path.
     */
    public function forNewEvent(EventWizardPath $path): EventWizardProgress
    {
        return new EventWizardProgress(
            competitionId: null,
            path: $path,
            steps: $path->steps(),
            doneSteps: [],
        );
    }

    /**
     * The backfill path (creation-wizard.md "Backfill"): its event is no draft, so nothing is derived - every step before
     * the shown one is done (the event exists from the second step on: competitionId).
     */
    public function forBackfill(null|string $competitionId, EventWizardStep $current): EventWizardProgress
    {
        $steps = EventWizardPath::Backfill->steps();
        $position = array_search($current, $steps, true);

        return new EventWizardProgress(
            competitionId: $competitionId,
            path: EventWizardPath::Backfill,
            steps: $steps,
            doneSteps: $position === false ? [] : array_slice($steps, 0, $position),
        );
    }

    public function of(EventWizardState $state): EventWizardProgress
    {
        $path = EventWizardPath::of($state->isEdition, $state->roundsCount, $state->calendarEvent);
        // An edition belongs to its series' wizard (ofSeries()), never one of its own
        $steps = $state->isEdition ? [] : $path->steps();

        return new EventWizardProgress(
            competitionId: $state->competitionId,
            path: $path,
            steps: $steps,
            doneSteps: array_values(array_filter($steps, static fn (EventWizardStep $step): bool => self::done($step, $state))),
            state: $state,
        );
    }

    public function ofSeries(EventWizardSeriesState $state): EventWizardProgress
    {
        $steps = EventWizardPath::Series->steps();

        return new EventWizardProgress(
            competitionId: null,
            path: EventWizardPath::Series,
            steps: $steps,
            doneSteps: array_values(array_filter($steps, static fn (EventWizardStep $step): bool => match ($step) {
                EventWizardStep::SeriesBasics => true,
                EventWizardStep::Dates => $state->editionsCount > 0,
                default => false,
            })),
            seriesId: $state->seriesId,
        );
    }

    private static function done(EventWizardStep $step, EventWizardState $state): bool
    {
        return match ($step) {
            EventWizardStep::Basics => true,
            EventWizardStep::Puzzle => $state->singleRoundId !== null && $state->roundPuzzlesCount > 0,
            EventWizardStep::Extras => $state->extrasOn,
            EventWizardStep::Structure => $state->roundsCount >= 2,
            EventWizardStep::Puzzles => $state->roundsCount >= 2 && $state->roundsWithoutPuzzle === 0,
            EventWizardStep::Review => false,
            // The series path's steps are never an event's (ofSeries())
            EventWizardStep::SeriesBasics, EventWizardStep::Dates, EventWizardStep::SeriesReview => false,
            // The backfill path is never a draft's (forBackfill())
            EventWizardStep::PastEvent, EventWizardStep::PastPuzzles, EventWizardStep::LinkResults, EventWizardStep::PastDone => false,
        };
    }
}
