<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * One team of AddLeagueEntrantsFromEntries: the entry it is made from, the new team's id, name, division and side.
 */
final readonly class LeagueEntrantFromEntry
{
    public function __construct(
        public UuidInterface $entrantId,
        public RoundEntryRef $entry,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
    ) {
    }
}
