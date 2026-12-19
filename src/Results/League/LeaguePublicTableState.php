<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What a division's public grid shows beyond the computed LeagueTable (LeaguePublicTablesBuilder, one per table, in
 * the same order): its season's weeks, the gap of every placed team to the leader (`behind`, in the table's format,
 * never negative; `behindSign` "+" when lower is better, "−" otherwise), the next night still to come and the weeks
 * played but not counted yet (their results not published), the rule chips and the plain-words explanation for its
 * season of `weeks` weeks, and why a team has no place (`noPlace` - from the count policy's required() and
 * minWeeksToRank() and the scoring mode's ranksOnlyComplete(), never invented by the template; once `allCounted` without
 * "yet" - the rows without a place are then folded away under the table). The overall table
 * also says each team's usual division (`usualDivision` - where most of its values were earned, ties to the team's own
 * division): its values from there carry no mark, the others do (2026-12-19). Never in the JSON or the APIs.
 */
readonly final class LeaguePublicTableState
{
    /**
     * @param list<LeaguePublicWeek> $weeks
     * @param array<string, int> $behind team id => gap to the leader (placed teams below the first place only)
     * @param list<LeaguePublicWeek> $playedNotCounted
     * @param list<TranslatableMessage> $chips
     * @param list<TranslatableMessage> $rules "How scoring works" after $describe: scoring, a missed week (LeagueRulesInWords), the tie-breaks
     * @param array<string, string> $usualDivision the overall table only: team id => the division it plays in most
     */
    public function __construct(
        public array $weeks,
        public array $behind,
        public string $behindSign,
        public null|DateTimeImmutable $nextNight,
        public bool $nextNightTimeKnown,
        // false = the next night's day is not known yet: $nextNight is the first day of its week (RoundDay)
        public bool $nextNightDayKnown,
        public array $playedNotCounted,
        public array $chips,
        public TranslatableMessage $describe,
        public array $rules,
        public TranslatableMessage $noPlace,
        public bool $sharedPlaces,
        public array $usualDivision = [],
        // Two placed teams with the same total and different places (the key's "decided by the tie rule" line)
        public bool $tieBroken = false,
        // Every week of the season set so far is counted and nothing is known to come - no night ahead, none waiting for its
        // results. Nothing records how long a season is planned to be, so this is never "the season is over"
        public bool $allCounted = false,
        // The count rule in short ("Best 10 of 12 weeks") - the key says with it why a struck result does not count
        public null|TranslatableMessage $countSummary = null,
    ) {
    }
}
