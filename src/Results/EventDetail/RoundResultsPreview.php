<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventDetail;

use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EditionRoundPuzzle;
use SpeedPuzzling\Web\Results\PublishedDivisionRanking;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Results\RoundResult;

/**
 * The top 3 of a finished round, linked to its results page (docs/features/events-page/detail-pages.md "Results on the
 * event page"): on an event or edition page with two or more rounds the latest finished round, on a series page the
 * latest finished edition's. The same rows, in the same order and with the same rules, as the round results page shows
 * first - the organiser's published official results when there are some, else the round's results (GetRoundResults:
 * blocked players hidden, private players masked by the partial, suspicious times left out, anonymous teams kept). Where
 * the organizer's results were imported only they are shown, also when they are fewer than three.
 */
readonly final class RoundResultsPreview
{
    public const int SHOWN = 3;

    /**
     * @param list<RoundResult> $results the first SHOWN of the round's list (of its first puzzle with results, or its relay teams)
     * @param list<PublishedRoundEntry> $officialEntries the first SHOWN published official entries - set instead of $results
     * @param list<PublishedDivisionRanking> $officialRankings a round with divisions: the first SHOWN of each division's
     *     own ranking (round-results.md "Divisions") - empty otherwise
     */
    public function __construct(
        public string $competitionId,
        public bool $isOnline,
        public EditionRoundDetail $round,
        // the round results page ("All results")
        public string $url,
        // what the times were set on - its piece count says "412 / 1000" for an unfinished result
        public EditionRoundPuzzle $puzzle,
        public array $results = [],
        public array $officialEntries = [],
        // the edition's or event's name - the series page names what the podium is of
        public null|string $eventName = null,
        public array $officialRankings = [],
    ) {
    }

    /**
     * The official rankings the preview shows: each division's top SHOWN on a round with divisions, else the round's
     *
     * @return list<PublishedDivisionRanking>
     */
    public function rankings(): array
    {
        return $this->officialRankings !== [] ? $this->officialRankings : [new PublishedDivisionRanking(null, $this->officialEntries)];
    }

    /**
     * The round's results come from the organizer's results sheet - ranked, like on the round results page
     * (RoundResultsPage::hasOrganizerResults())
     */
    public function hasOrganizerResults(): bool
    {
        return array_any($this->results, static fn (RoundResult $result): bool => $result->fromOrganizer || $result->relayResultId !== null);
    }

    public function isOfficial(): bool
    {
        return $this->officialEntries !== [];
    }
}
