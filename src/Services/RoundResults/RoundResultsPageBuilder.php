<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetPublishedRoundResults;
use SpeedPuzzling\Web\Query\GetRoundPuzzlesHeldElsewhere;
use SpeedPuzzling\Web\Query\GetRoundResults;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EditionRoundPuzzle;
use SpeedPuzzling\Web\Results\EventDetail\RoundResultsPreview;
use SpeedPuzzling\Web\Results\PublishedDivisionRanking;
use SpeedPuzzling\Web\Results\RoundResult;
use SpeedPuzzling\Web\Results\RoundResultsPage;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Value\EventTitle;

/**
 * Everything the round result page shows - shared by the standalone event route and the series edition
 * route, which differ only in how they find the competition.
 */
readonly final class RoundResultsPageBuilder
{
    public function __construct(
        private GetCompetitionEvents $getCompetitionEvents,
        private GetEditionRounds $getEditionRounds,
        private GetRoundResults $getRoundResults,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private ClockInterface $clock,
        private ResolveDifficultyTiers $resolveDifficultyTiers,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private SecretPuzzleRefusalMessage $secretPuzzleRefusalMessage,
        private GetRoundPuzzlesHeldElsewhere $getRoundPuzzlesHeldElsewhere,
        private GetPublishedRoundResults $getPublishedRoundResults,
        private GetUnofficialRoundResults $getUnofficialRoundResults,
    ) {
    }

    /**
     * @param null|string $seriesName the series of an edition - the page titles name it with the edition
     * @param null|string $challenge `?challenge=` - one challenge's ranking of a pick round (real events W4)
     * @param null|string $division `?division=` - one division's official results (shared-puzzles-and-divisions.md D5)
     * @param bool $draftPreview the caller checked that the event is hidden as a draft and the viewer may edit it - its
     *     team previews the page (docs/features/organizations/README.md "Drafts"); nobody else ever gets this far
     * @throws CompetitionRoundNotFound
     */
    public function build(string $competitionId, string $roundSlug, null|string $seriesName = null, null|string $challenge = null, null|string $division = null, bool $draftPreview = false): RoundResultsPage
    {
        // Results of a competition nobody can pick in the add-time form are not public either - only a draft's own team
        // previews them (no statement for that: the caller decided it from the loaded entity and the voter)
        if ($draftPreview === false && $this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionRoundNotFound();
        }

        $allRounds = $this->getEditionRounds->forCompetition($competitionId);
        $rounds = array_values(array_filter(
            $allRounds,
            static fn (EditionRoundDetail $round): bool => $round->slug !== null,
        ));

        $position = null;
        foreach ($rounds as $index => $candidate) {
            if ($candidate->slug === $roundSlug) {
                $position = $index;
                break;
            }
        }

        if ($position === null) {
            throw new CompetitionRoundNotFound();
        }

        $event = $this->getCompetitionEvents->byId($competitionId);

        return $this->forLoadedRound(
            event: $event,
            eventTitle: EventTitle::forCompetition($event, $seriesName, $allRounds, $this->clock->now()),
            round: $rounds[$position],
            rounds: $rounds,
            challenge: $challenge,
            division: $division,
            draftPreview: $draftPreview,
        );
    }

    /**
     * The page of a round the caller already loaded - the event and edition pages show a single round's results inline
     * (docs/features/events-page/detail-pages.md "Results on the event page") with exactly what this page shows, without
     * reading the event, its rounds and its visibility a second time. The caller has checked that the event is publicly
     * visible - or that it is a draft the viewer may edit (`$draftPreview`, docs/features/organizations/README.md "Drafts").
     *
     * @param list<EditionRoundDetail> $rounds the competition's rounds that have a result page, by start
     */
    public function forLoadedRound(
        CompetitionEvent $event,
        EventTitle $eventTitle,
        EditionRoundDetail $round,
        array $rounds,
        null|string $challenge = null,
        null|string $division = null,
        bool $draftPreview = false,
    ): RoundResultsPage {
        $position = 0;

        foreach ($rounds as $index => $candidate) {
            if ($candidate->id === $round->id) {
                $position = $index;
                break;
            }
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $now = $this->clock->now();
        // Its stopwatch started before the schedule counts (spws-demo-ux-leftovers.md §4)
        $hasStarted = $round->startedAt($now) <= $now;

        // A puzzle this round revealed may still be secret on the whole site (another round keeps it hidden longer):
        // the page leaves it out (GetEditionRounds) and nobody can log a time on it yet - say when it opens
        $stillSecret = [];

        foreach ($this->getRoundPuzzlesHeldElsewhere->forRound($round->id) as $puzzleId) {
            $pending = $this->secretPuzzleAccess->pendingReveal($puzzleId);

            if ($pending !== null) {
                $stillSecret[] = $this->secretPuzzleRefusalMessage->heldElsewhere($pending);
            }
        }

        // The relay teams of a relay round (solo-and-relays.md §2) come with the round's results, in the same statement
        [$results, $relayResults] = $this->getRoundResults->forRoundWithRelays($round, $viewer?->playerId);

        return new RoundResultsPage(
            event: $event,
            eventTitle: $eventTitle,
            round: $round,
            rounds: $rounds,
            previousRound: $rounds[$position - 1] ?? null,
            nextRound: $rounds[$position + 1] ?? null,
            results: $results,
            hasStarted: $hasStarted,
            // A draft's preview: no time can be linked to an event that is not public (the add form's picker refuses it)
            canAddTime: $viewer !== null && $hasStarted && $draftPreview === false,
            officialResultsLink: $round->resultsLink !== null
                ? $round->resultsLink . (str_contains($round->resultsLink, '?') ? '&' : '?') . 'utm_source=myspeedpuzzling'
                : $event->resultsLink,
            // Only puzzles whose picture is out - a puzzle still under wraps until the round starts shows no tier
            stillSecret: $stillSecret,
            difficultyTiers: $this->resolveDifficultyTiers->forViewer($viewer, array_map(
                static fn (EditionRoundPuzzle $puzzle): string => $puzzle->puzzleId,
                array_filter($round->puzzles, static fn (EditionRoundPuzzle $puzzle): bool => $puzzle->puzzleImage !== null),
            )),
            // Queried only for a published round - any other round page runs exactly what it ran before
            officialResults: $round->resultsPublished ? $this->getPublishedRoundResults->forRound($round, $viewer?->playerId, $challenge, $division) : null,
            relayResults: $relayResults,
            unofficialResults: $round->resultsPublished && $round->hasUnofficialResults
                ? $this->getUnofficialRoundResults->publicOfRound($round->id, $viewer?->playerId)
                : [],
        );
    }

    /**
     * The top 3 of a round with results (RoundResultsPreview) - the first rows the round results page shows: its
     * published official results when there are some, else its relay teams or the list of its first puzzle with
     * results. One statement for a round of player times (two when teams need their members), the published results'
     * own for a published round. Null when the round shows no puzzle (a secret one is dropped by GetEditionRounds) or
     * nothing to rank. The caller has checked that the event is publicly visible, or that it is a draft its viewer may
     * edit (the team's preview, EventPageResultsResolver).
     */
    public function preview(string $competitionId, bool $isOnline, EditionRoundDetail $round, string $url, null|string $eventName = null): null|RoundResultsPreview
    {
        if ($round->puzzles === []) {
            return null;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $firstPuzzle = array_values($round->puzzles)[0];

        if ($round->resultsPublished) {
            $official = $this->getPublishedRoundResults->forRound($round, $viewer?->playerId);

            if ($official !== null && $official->entries !== []) {
                return new RoundResultsPreview(
                    competitionId: $competitionId,
                    isOnline: $isOnline,
                    round: $round,
                    url: $url,
                    puzzle: $firstPuzzle,
                    officialEntries: array_slice($official->entries, 0, RoundResultsPreview::SHOWN),
                    eventName: $eventName,
                    // A round with divisions: the top 3 of each division, as the round page opens on each one's ranking
                    officialRankings: $official->bySections() ? PublishedDivisionRanking::topOf($official->rankingGroups(), RoundResultsPreview::SHOWN) : [],
                );
            }
        }

        [$results, $relayResults] = $this->getRoundResults->forRoundWithRelays($round, $viewer?->playerId);

        if ($relayResults !== []) {
            return new RoundResultsPreview(
                competitionId: $competitionId,
                isOnline: $isOnline,
                round: $round,
                url: $url,
                puzzle: $firstPuzzle,
                results: array_slice($relayResults, 0, RoundResultsPreview::SHOWN),
                eventName: $eventName,
            );
        }

        // The round's own puzzles only - a puzzle the read model left out (still secret) is never previewed
        foreach ($round->puzzles as $puzzle) {
            $puzzleResults = $results[$puzzle->puzzleId] ?? [];

            if ($puzzleResults !== []) {
                return new RoundResultsPreview(
                    competitionId: $competitionId,
                    isOnline: $isOnline,
                    round: $round,
                    url: $url,
                    puzzle: $puzzle,
                    // Where the organizer's results exist only they are shown: an added time never fills a free row
                    results: array_slice(array_values(array_filter($puzzleResults, static fn (RoundResult $result): bool => !$result->addedBesideOrganizer)), 0, RoundResultsPreview::SHOWN),
                    eventName: $eventName,
                );
            }
        }

        return null;
    }
}
