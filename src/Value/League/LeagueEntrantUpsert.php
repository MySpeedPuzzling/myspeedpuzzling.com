<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One team of UpsertLeagueEntrants, matched by its tickets (external ids, case and outer spaces ignored) - at least one.
 */
final readonly class LeagueEntrantUpsert
{
    /**
     * @param list<string> $externalIds
     */
    public function __construct(
        public array $externalIds,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
    ) {
    }
}
