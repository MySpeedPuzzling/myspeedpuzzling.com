<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What UpsertLeagueEntrantsHandler did: the teams created and updated, and the rows it skipped - by the row's first
 * ticket as given: a ticket of a removed team (`skippedRemoved`; restore the team first) or tickets of two teams
 * (`skippedConflicting`; merge them first).
 */
final readonly class LeagueEntrantsUpserted
{
    /**
     * @param list<string> $skippedRemoved
     * @param list<string> $skippedConflicting
     */
    public function __construct(
        public int $created,
        public int $updated,
        public array $skippedRemoved = [],
        public array $skippedConflicting = [],
    ) {
    }
}
