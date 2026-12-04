<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One team of UpsertLeagueEntrants, matched by its ticket (external id, case and outer spaces ignored).
 */
final readonly class LeagueEntrantUpsert
{
    public function __construct(
        public string $externalId,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
    ) {
    }
}
