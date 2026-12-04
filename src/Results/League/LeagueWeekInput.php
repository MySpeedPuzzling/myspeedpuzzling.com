<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A week as the calculator sees it: `countsAtAll` = the week's `counts` setting; `counted` = it counts now for a league without divisions (its field is non-empty in this view - public: published rounds of public events; organiser: anything recorded) - with divisions per (week, division): LeagueInput::isCounted(). `name` null = "Week {position}".
 */
readonly final class LeagueWeekInput
{
    public function __construct(
        public string $id,
        public int $position,
        public null|string $name,
        public bool $countsAtAll,
        public bool $counted,
        public null|\DateTimeImmutable $startsOn = null,
    ) {
    }
}
