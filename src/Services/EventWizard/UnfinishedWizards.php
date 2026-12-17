<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use SpeedPuzzling\Web\Query\GetEventWizardState;
use SpeedPuzzling\Web\Query\GetManagedLeagues;
use SpeedPuzzling\Web\Query\GetUnfinishedEvents;
use SpeedPuzzling\Web\Results\LeagueManage\ManagedLeague;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\UnfinishedWizard;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;

/**
 * "Continue where you left off" on "What do you want to add?" (creation-wizard.md "Unfinished first"): the player's draft
 * events, their series without a date yet and their leagues not published - each with the step its Continue opens
 * (EventWizardContinueController, EventWizardSeriesContinueController, LeagueWizardContinueController). And what of "New
 * dates for one of your series?" is left once those are taken out. Three statements, however many there are.
 */
readonly final class UnfinishedWizards
{
    public function __construct(
        private GetUnfinishedEvents $getUnfinishedEvents,
        private GetEventWizardState $getEventWizardState,
        private GetManagedLeagues $getManagedLeagues,
        private EventWizardSteps $eventWizardSteps,
    ) {
    }

    /**
     * @param list<ManagedSeries> $series every series the player runs
     *
     * @return array{list<UnfinishedWizard>, list<ManagedSeries>} the one started last first (the ids are UUIDv7), and the
     *     series new dates can be added to
     */
    public function split(string $playerId, array $series): array
    {
        $leagues = array_values(array_filter($this->getManagedLeagues->forPlayer($playerId, false), static fn (ManagedLeague $league): bool => $league->published === false));
        $leagueHomes = array_map(static fn (ManagedLeague $league): string => $league->homeId, $leagues);
        $unfinished = [...$this->events($playerId), ...array_map(static fn (ManagedLeague $league): UnfinishedWizard => new UnfinishedWizard(
            kind: UnfinishedWizard::LEAGUE,
            id: $league->id,
            name: $league->name,
            nextStepKey: ($league->weekCount === 0 ? LeagueWizardStep::Places : LeagueWizardStep::Review)->labelKey(),
        ), $leagues)];
        $forNewDates = [];

        foreach ($series as $one) {
            // The draft page a league made for itself is that league's work, not a second one
            if ($one->isDraft && in_array($one->id, $leagueHomes, true)) {
                continue;
            }

            // A draft with dates was kept as one on purpose: it stays among the series to add the next dates to
            if ($one->isDraft && $one->datesCount === 0) {
                $unfinished[] = new UnfinishedWizard(UnfinishedWizard::SERIES, $one->id, $one->name, nextStepKey: EventWizardStep::Dates->labelKey());
            } else {
                $forNewDates[] = $one;
            }
        }

        usort($unfinished, static fn (UnfinishedWizard $one, UnfinishedWizard $other): int => $other->id <=> $one->id);

        return [$unfinished, $forNewDates];
    }

    /**
     * The league not published yet whose home this series is - what is set up is the league, never the series' own dates.
     * Null = none; the one started last when there are several.
     */
    public function leagueOfSeries(PlayerProfile $player, string $seriesId): null|string
    {
        return self::startedLast($this->getManagedLeagues->forPlayer($player->playerId, $player->isAdmin, seriesId: $seriesId));
    }

    /**
     * The league not published yet that holds nights of this event (an organization's league has no series)
     */
    public function leagueOfEvent(PlayerProfile $player, string $competitionId): null|string
    {
        return self::startedLast(array_filter(
            $this->getManagedLeagues->forPlayer($player->playerId, $player->isAdmin, competitionId: $competitionId),
            static fn (ManagedLeague $league): bool => $league->holdsEvent,
        ));
    }

    /**
     * @param array<ManagedLeague> $leagues
     */
    private static function startedLast(array $leagues): null|string
    {
        $ids = array_map(static fn (ManagedLeague $league): string => $league->id, array_filter($leagues, static fn (ManagedLeague $league): bool => $league->published === false));

        return $ids === [] ? null : max($ids);
    }

    /**
     * @return list<UnfinishedWizard>
     */
    private function events(string $playerId): array
    {
        $events = $this->getUnfinishedEvents->forPlayer($playerId);
        $states = $this->getEventWizardState->ofMany(array_map(static fn (UnfinishedWizard $event): string => $event->id, $events));

        return array_map(fn (UnfinishedWizard $event): UnfinishedWizard => new UnfinishedWizard(
            kind: $event->kind,
            id: $event->id,
            name: $event->name,
            day: $event->day,
            nextStepKey: isset($states[$event->id]) ? $this->eventWizardSteps->of($states[$event->id])->firstNotDone()?->labelKey() : null,
        ), $events);
    }
}
