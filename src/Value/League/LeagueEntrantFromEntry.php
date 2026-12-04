<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * One team of AddLeagueEntrantsFromEntries: the entry it is made from, the new team's id, name, division and side.
 * `alsoEntries` = more entries of the same team the organiser grouped with it ("Add all as new teams": the same people,
 * or the same name at another event) - their people are linked to the one new team too.
 */
final readonly class LeagueEntrantFromEntry
{
    public function __construct(
        public UuidInterface $entrantId,
        public RoundEntryRef $entry,
        public string $name,
        public null|string $divisionId = null,
        public null|string $groupId = null,
        /** @var list<RoundEntryRef> */
        public array $alsoEntries = [],
    ) {
    }
}
