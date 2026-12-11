<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

/**
 * Which results the statistics page counts: everything, or solo, pair or team results only (docs/features/player-statistics.md).
 * The value is the page's `scope` query parameter; All has none.
 */
enum StatisticsScope: string
{
    case All = 'all';
    case Solo = 'solo';
    case Pair = 'pair';
    case Team = 'team';

    public static function fromQuery(null|string $value): self
    {
        return self::tryFrom((string) $value) ?? self::All;
    }

    /**
     * The value for the page's URL - null keeps the parameter out for All
     */
    public function queryValue(): null|string
    {
        return $this === self::All ? null : $this->value;
    }

    /**
     * The puzzling types (puzzle_solving_time.puzzling_type) this scope counts
     *
     * @return non-empty-list<'solo'|'duo'|'team'>
     */
    public function puzzlingTypes(): array
    {
        return match ($this) {
            self::All => ['solo', 'duo', 'team'],
            self::Solo => ['solo'],
            self::Pair => ['duo'],
            self::Team => ['team'],
        };
    }

    /**
     * The type whose times the sizes list and the personal bests show: a pair's time is no solo time, so "All" shows
     * the solo times next to every result's count
     *
     * @return 'solo'|'duo'|'team'
     */
    public function timesType(): string
    {
        return match ($this) {
            self::All, self::Solo => 'solo',
            self::Pair => 'duo',
            self::Team => 'team',
        };
    }
}
