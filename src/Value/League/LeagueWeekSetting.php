<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use DateTimeImmutable;

/**
 * One week of SetLeagueWeeks - an existing week by its id (kept), or a new one (id null). The list's order is the weeks'
 * order. `name` null = "Week N"; `counts` false = a week that never counts (e.g. an awards night kept as a week).
 */
final readonly class LeagueWeekSetting
{
    /**
     * @param list<LeagueWeekRoundSetting> $rounds
     */
    public function __construct(
        public null|string $id,
        public null|string $name = null,
        public null|DateTimeImmutable $startsOn = null,
        public bool $counts = true,
        public array $rounds = [],
    ) {
    }

    /**
     * @return array{id: null|string, name: null|string, startsOn: null|string, counts: bool, rounds: list<array{roundId: string, leagueDivisionId: null|string, competitionDivisionId: null|string, makeUp: bool}>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id === null ? null : strtolower($this->id),
            'name' => $this->name,
            'startsOn' => $this->startsOn?->format('Y-m-d'),
            'counts' => $this->counts,
            'rounds' => array_map(static fn (LeagueWeekRoundSetting $round): array => $round->toArray(), $this->rounds),
        ];
    }
}
