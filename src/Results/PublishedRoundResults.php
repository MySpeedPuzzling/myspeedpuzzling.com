<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\TimeGap;

/**
 * A round's published official results as the public round page shows them to one viewer (GetPublishedRoundResults,
 * docs/features/competitions-management/official-results.md).
 */
readonly final class PublishedRoundResults
{
    /**
     * @param list<PublishedRoundEntry> $entries the ranked entries the viewer may see, in ranking order - of the chosen
     *     division only when one is chosen
     * @param list<RoundDivision> $divisions the divisions the round uses (shared-puzzles-and-divisions.md D5) - none: no
     *     filter, no labels
     * @param list<PublishedChallengeRow> $challengeRows the `?challenge=` view (real events W4): the entries the viewer may
     *     see by their place in that challenge, the unranked after - empty without one
     * @param array<string, int> $rankedCountByDivision
     */
    public function __construct(
        public array $entries,
        // The piece count of the round's one puzzle ("479 / 500 pcs") - null when the round has several or it is hidden
        public null|int $piecesCount,
        // The puzzle "Add to my profile" logs a time on - null when the round offers none (several puzzles, not revealed)
        public null|string $profilePuzzleId,
        // Every ranked entry of the round - of the chosen division (A12) -, whoever the viewer is (the rows hidden from
        // them included)
        public int $rankedCount = 0,
        // "Is your name here? Connect it": the viewer is linked to no entry of the round, and some names are nobody's
        public bool $offersConnecting = false,
        // The challenge `?challenge=` asked for (a shown puzzle of a pick round of K ≥ 2) - null = the round's ranking
        public null|RoundPuzzleSlot $challenge = null,
        public array $challengeRows = [],
        /**
         * Per row (entry ref) offering "This is my time - link it" (OfficialEntryProfileState::LinkToRound): the
         * viewer's time on the round's puzzle that no round holds yet, with that row's result
         *
         * @var array<string, string>
         */
        public array $linkableTimeIds = [],
        public array $divisions = [],
        // The division the page is filtered to (`?division=`) - null: every entry
        public null|RoundDivision $division = null,
        // `?division=all` on a round with divisions: every entry in one ranking, as asked - the page otherwise opens on
        // each division's own ranking (rankingGroups())
        public bool $allTogether = false,
        // How many are ranked in each division, whoever the viewer is (OfficialRoundEntrants::$rankedCountByDivision)
        public array $rankedCountByDivision = [],
        /**
         * How long each entry that kept going into the extra time without finishing solved, by entry ref
         * (GetKeptGoingSolvedSeconds, docs/features/online-competitions/extra-time.md) - its pace is over this
         *
         * @var array<string, int>
         */
        public array $keptGoingSeconds = [],
    ) {
    }

    /**
     * The time an unfinished entry's pieces were placed in - its PPM and estimated finish are worked out over it: the
     * round's limit, or for whoever kept going into the extra time the time they solved - the limit too while that is
     * not known (no run, no clock: GetKeptGoingSolvedSeconds)
     */
    public function unfinishedSeconds(PublishedRoundEntry $entry, null|int $minutesLimit): null|int
    {
        if ($this->placedPastTheLimit($entry)) {
            return $this->keptGoingSeconds[$entry->ref->toString()];
        }

        return $minutesLimit !== null ? $minutesLimit * 60 : null;
    }

    /**
     * Whether unfinishedSeconds() is the time solved into the extra time, not the limit - its PPM and estimate say so in
     * their tooltips (a marked entry whose solved time is not known keeps the limit, and the limit's words)
     */
    public function placedPastTheLimit(PublishedRoundEntry $entry): bool
    {
        return $entry->result->inExtraTime && isset($this->keptGoingSeconds[$entry->ref->toString()]);
    }

    /**
     * How long an unfinished entry that kept going into the extra time solved - null for every other entry and while it
     * is not known (GetKeptGoingSolvedSeconds). "Add to my profile" stores it on the result (OfficialEntryTimePrefill).
     */
    public function keptGoingSecondsOf(PublishedRoundEntry $entry): null|int
    {
        if ($entry->result->isUnfinished() === false || $entry->result->inExtraTime === false) {
            return null;
        }

        return $this->keptGoingSeconds[$entry->ref->toString()] ?? null;
    }

    /**
     * The division chips: the divisions somebody is ranked in - a division without results has no section and no chip
     * (review 2026-12-18), unless the page is filtered to it
     *
     * @return list<RoundDivision>
     */
    public function divisionChips(): array
    {
        return array_values(array_filter(
            $this->divisions,
            fn (RoundDivision $division): bool => ($this->rankedCountByDivision[$division->id] ?? 0) > 0 || $this->division?->id === $division->id,
        ));
    }

    /**
     * The rankings the page shows (round-results.md "Divisions"): a round with divisions opens on each division's own
     * ranking, in the event's order (a division nobody is ranked in is left out), then the entries no division holds;
     * one ranking otherwise - without divisions, filtered to one (`?division=`), all together (`?division=all`) or a
     * challenge.
     *
     * @return list<PublishedDivisionRanking>
     */
    public function rankingGroups(): array
    {
        if (!$this->bySections()) {
            return [new PublishedDivisionRanking(null, $this->entries, rankedCount: $this->rankedCount)];
        }

        $rankings = [];

        foreach ($this->divisions as $division) {
            $entries = array_values(array_filter($this->entries, static fn (PublishedRoundEntry $entry): bool => $entry->division?->id === $division->id));

            if ($entries !== []) {
                $rankings[] = new PublishedDivisionRanking($division, $entries, rankedCount: $this->rankedCountByDivision[$division->id] ?? 0);
            }
        }

        $without = array_values(array_filter($this->entries, static fn (PublishedRoundEntry $entry): bool => $entry->division === null));

        if ($without !== []) {
            $rankings[] = new PublishedDivisionRanking(null, $without, withoutDivision: true, rankedCount: $this->rankedCount);
        }

        return $rankings;
    }

    /** The page shows each division's own ranking - a round with divisions, neither filtered nor all together */
    public function bySections(): bool
    {
        return $this->divisions !== [] && $this->division === null && $this->allTogether === false && $this->challenge === null;
    }

    /**
     * Who is how far behind in the challenge's own ranking, by entry ref
     *
     * @return array<string, TimeGap>
     */
    public function challengeGaps(): array
    {
        $seconds = [];

        foreach ($this->challengeRows as $row) {
            $seconds[$row->entry->ref->toString()] = $row->rank !== null ? $row->seconds() : null;
        }

        return TimeGap::listOf($seconds);
    }

    public function linkableTimeId(PublishedRoundEntry $entry): null|string
    {
        return $this->linkableTimeIds[$entry->ref->toString()] ?? null;
    }

    /**
     * What the viewer's own entry offers them to add - a round's result, or each puzzle of a `pick` round's. Only an entry
     * the organiser linked to them: one that merely carries their name says so in its row
     *
     * @return list<OwnOfficialTime>
     */
    public function viewersOffers(EditionRoundDetail $round): array
    {
        $offers = [];

        foreach ($this->entries as $entry) {
            if ($entry->isViewers) {
                array_push($offers, ...array_filter(
                    OwnOfficialTime::listOf($round, $entry, $this->profilePuzzleId, null, null),
                    static fn (OwnOfficialTime $time): bool => $time->isOffered(),
                ));
            }
        }

        return $offers;
    }

    public function hasSolvedOffline(): bool
    {
        return array_any($this->entries, static fn (PublishedRoundEntry $entry): bool => $entry->solvedOffline);
    }

    public function hasQualified(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry->qualified) {
                return true;
            }
        }

        return false;
    }

    /**
     * What `?division=` carries for a division's chip: its short label when no other division of the round shares it,
     * else its id
     */
    public function divisionFilterValue(RoundDivision $division): string
    {
        if ($division->shortName === null) {
            return $division->id;
        }

        $short = mb_strtolower($division->shortName);
        $sharing = array_filter(
            $this->divisions,
            static fn (RoundDivision $other): bool => mb_strtolower($other->shortName ?? $other->name) === $short,
        );

        return count($sharing) === 1 ? $division->shortName : $division->id;
    }

    public function entry(string $ref): null|PublishedRoundEntry
    {
        foreach ($this->entries as $entry) {
            if ($entry->ref->toString() === strtolower($ref)) {
                return $entry;
            }
        }

        return null;
    }
}
