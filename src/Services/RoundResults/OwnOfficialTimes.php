<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetLinkableSolvingTimes;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Query\OfficialEntryProfileStates;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\LooseSolvingTime;
use SpeedPuzzling\Web\Results\OwnOfficialTime;
use SpeedPuzzling\Web\Results\OwnOfficialTimesOfEvent;
use SpeedPuzzling\Web\Results\PublishedEntryPuzzle;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Results\RoundEntriesOfViewer;
use SpeedPuzzling\Web\Results\RoundResultsPage;
use SpeedPuzzling\Web\Services\EventWizard\LinkMyResultsEntry;

/**
 * "Your official times" (docs/features/competitions-management/official-results.md "Your official times, all in one place"):
 * every published result of an event the organiser linked to the signed-in player, with what it offers them. The card on
 * the event's page, the list and the page after connecting to a name ask here, so the number on the card is the number of
 * rows that say "Add". Only linked entries: one that merely carries their name stays on its round's page, where they see
 * the whole table and can judge.
 *
 * Nothing at an online event: its pages stay as they are until the events of February 2027 are over (docs/TODO.md).
 */
readonly final class OwnOfficialTimes
{
    public function __construct(
        private OfficialEntrantsView $officialEntrantsView,
        private OfficialEntryProfileStates $officialEntryProfileStates,
        private GetLinkableSolvingTimes $getLinkableSolvingTimes,
        private CompetitionRepository $competitionRepository,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private GetCompetitionEvents $getCompetitionEvents,
        private GetEditionRounds $getEditionRounds,
    ) {
    }

    /**
     * For a page that has loaded nothing of the event - null where the list does not exist: an event that is not public
     * (a draft for its own team too, nobody's time goes there) or an online one
     */
    public function ofCompetition(string $competitionId, string $viewerPlayerId): null|OwnOfficialTimesOfEvent
    {
        if ($this->hasList($competitionId) === false) {
            return null;
        }

        $event = $this->getCompetitionEvents->byId($competitionId);

        if ($event->hasPublishedOfficialResults === false) {
            return new OwnOfficialTimesOfEvent($event, []);
        }

        return $this->ofEvent($event, array_values($this->getEditionRounds->forCompetition($competitionId)), $viewerPlayerId);
    }

    public function hasList(string $competitionId): bool
    {
        return $this->isCompetitionPubliclyVisible->check($competitionId) && EventIsOnline::of($this->competitionRepository->get($competitionId)) === false;
    }

    /**
     * For the event's page, which knows all this already: how many are to add - null = no card. No statement for a guest,
     * somebody not connected, an online event or one without published results.
     *
     * @param list<EditionRoundDetail> $rounds
     */
    public function countForEventPage(CompetitionEvent $event, array $rounds, bool $isOnline, bool $isPubliclyVisible, bool $viewerIsGoing, null|string $viewerPlayerId): null|int
    {
        if ($viewerPlayerId === null || $viewerIsGoing === false || $isPubliclyVisible === false || $isOnline || $event->hasPublishedOfficialResults === false) {
            return null;
        }

        $count = $this->ofEvent($event, $rounds, $viewerPlayerId)->countToAdd();

        return $count > 0 ? $count : null;
    }

    /**
     * What stands above the puzzles of a round's page: the results of this round the viewer can add. The page has read its
     * entries already, so only a viewer with an offer costs a statement - the one that finds a time they may have saved for
     * the same solve, as on the list.
     *
     * @return list<OwnOfficialTime>
     */
    public function onRoundPage(RoundResultsPage $page, bool $isOnline, null|string $viewerPlayerId): array
    {
        if ($viewerPlayerId === null || $isOnline || $page->canAddTime === false || $page->officialResults === null) {
            return [];
        }

        return $this->withLooseResults($page->officialResults->viewersOffers($page->round), LinkMyResultsEntry::days($page->event, $page->rounds), $viewerPlayerId);
    }

    /**
     * @param list<EditionRoundDetail> $rounds
     */
    private function ofEvent(CompetitionEvent $event, array $rounds, string $viewerPlayerId): OwnOfficialTimesOfEvent
    {
        $published = [];

        foreach ($rounds as $round) {
            if ($round->resultsPublished) {
                $published[$round->id] = $round->category;
            }
        }

        $views = $this->officialEntrantsView->ofViewer($published, $viewerPlayerId);
        $own = [];

        foreach ($rounds as $round) {
            $view = $views[strtolower($round->id)] ?? null;

            if ($view === null) {
                continue;
            }

            $own[] = new RoundEntriesOfViewer($round, $round->isPick() ? array_map(
                static fn (PublishedRoundEntry $entry): PublishedRoundEntry => $entry->withPuzzleChips(PublishedEntryPuzzle::listOf($entry->puzzles, $round->puzzleSlots)),
                $view->entries,
            ) : $view->entries, $view);
        }

        $times = [];

        foreach ($this->officialEntryProfileStates->of($own, $viewerPlayerId) as $round) {
            foreach ($round->entries as $entry) {
                array_push($times, ...OwnOfficialTime::listOf(
                    $round->round,
                    $entry,
                    OfficialEntryProfileStates::profilePuzzleId($round->round, $round->view->roundPuzzlesCount),
                    $round->linkableTimeIds[$entry->ref->toString()] ?? null,
                    $viewerPlayerId,
                ));
            }
        }

        return new OwnOfficialTimesOfEvent($event, $this->withLooseResults($times, LinkMyResultsEntry::days($event, $rounds), $viewerPlayerId));
    }

    /**
     * People often type a time themselves before the organiser publishes, by their own stopwatch and so a few seconds off:
     * a result of theirs on the same puzzle, alone or with as many, that "Link my results" counts for this event may be
     * the same solve. Such a row says so and links first, on the list and on the round's page - and only one of the event page's two cards counts it.
     *
     * @param list<OwnOfficialTime> $times
     * @param array{0: null|DateTimeImmutable, 1: null|DateTimeImmutable} $days
     * @return list<OwnOfficialTime>
     */
    private function withLooseResults(array $times, array $days, string $viewerPlayerId): array
    {
        [$dayFrom, $dayTo] = $days;
        $puzzleIds = array_values(array_unique(array_map(
            static fn (OwnOfficialTime $time): string => $time->puzzleId,
            array_filter($times, static fn (OwnOfficialTime $time): bool => $time->isOffered()),
        )));

        if ($puzzleIds === [] || $dayFrom === null || $dayTo === null) {
            return $times;
        }

        $loose = $this->getLinkableSolvingTimes->likelyOnPuzzles($viewerPlayerId, $puzzleIds, $dayFrom, $dayTo);

        return array_map(static function (OwnOfficialTime $time) use ($loose): OwnOfficialTime {
            if ($time->isOffered() === false) {
                return $time;
            }

            $same = array_values(array_filter(
                $loose,
                static fn (LooseSolvingTime $result): bool => $result->puzzleId === strtolower($time->puzzleId) && $result->puzzlingType->value === $time->round->category->value,
            ));
            // Of several the one nearest to the official time is named, the latest of equal ones
            usort($same, static fn (LooseSolvingTime $a, LooseSolvingTime $b): int => abs(($a->seconds ?? 0) - ($time->seconds ?? 0)) <=> abs(($b->seconds ?? 0) - ($time->seconds ?? 0)));

            return $same !== [] ? $time->withMaybeTheSame($same[0]) : $time;
        }, $times);
    }
}
