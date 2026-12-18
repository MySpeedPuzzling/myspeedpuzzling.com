<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;

/**
 * How a ranking over time adds up (docs/features/leagues/ranking.md), stored whole in `league.rules` of a league of the
 * kind `rolling` in the shape of LeagueRules (`v`, `{key, params}` per family). `scoring` and `count` are the
 * leagues' own families; `period` and `together` exist only here, so a season's rules never change their shape. The count
 * policy's `minWeeks` is the fewest events in the period to be ranked.
 *
 * Pure: the keys and params are checked by RankingRuleBook.
 */
final readonly class RankingRules
{
    public const int VERSION = 1;

    public const string SCORING = LeagueRules::SCORING;
    public const string COUNT = LeagueRules::COUNT;
    public const string PERIOD = 'period';
    public const string TOGETHER = 'together';
    public const string EVENT_COUNTS = 'eventCounts';

    public const string DEFAULT_SCORING = 'points_field_size';
    public const string DEFAULT_COUNT = 'best_n';
    public const string DEFAULT_PERIOD = 'last_months';

    public function __construct(
        public LeagueRuleChoice $scoring = new LeagueRuleChoice(self::DEFAULT_SCORING),
        public LeagueRuleChoice $period = new LeagueRuleChoice(self::DEFAULT_PERIOD),
        public LeagueRuleChoice $count = new LeagueRuleChoice(self::DEFAULT_COUNT, ['dropTiming' => 'every_week']),
        public RankingTogether $together = RankingTogether::Sum,
        public int $version = self::VERSION,
        public RankingEventCounts $eventCounts = RankingEventCounts::Once,
    ) {
    }

    /**
     * @param array<mixed> $data a missing family takes its default
     *
     * @throws InvalidLeagueRules for a wrong shape
     */
    public static function fromArray(array $data): self
    {
        $defaults = new self();
        $together = $data[self::TOGETHER] ?? null;
        $version = $data['v'] ?? self::VERSION;
        $eventCounts = $data[self::EVENT_COUNTS] ?? null;

        return new self(
            scoring: array_key_exists(self::SCORING, $data) ? LeagueRuleChoice::fromArray($data[self::SCORING], self::SCORING) : $defaults->scoring,
            period: array_key_exists(self::PERIOD, $data) ? LeagueRuleChoice::fromArray($data[self::PERIOD], self::PERIOD) : $defaults->period,
            count: array_key_exists(self::COUNT, $data) ? LeagueRuleChoice::fromArray($data[self::COUNT], self::COUNT) : $defaults->count,
            together: is_string($together) ? RankingTogether::tryFrom($together) ?? $defaults->together : $defaults->together,
            version: is_int($version) ? $version : self::VERSION,
            eventCounts: is_string($eventCounts) ? RankingEventCounts::tryFrom($eventCounts) ?? $defaults->eventCounts : $defaults->eventCounts,
        );
    }

    /**
     * @return array{v: int, scoring: array{key: string, params: array<string, mixed>}, period: array{key: string, params: array<string, mixed>}, count: array{key: string, params: array<string, mixed>}, together: string, eventCounts: string}
     */
    public function toArray(): array
    {
        return [
            'v' => $this->version,
            self::SCORING => $this->scoring->toArray(),
            self::PERIOD => $this->period->toArray(),
            self::COUNT => $this->count->toArray(),
            self::TOGETHER => $this->together->value,
            self::EVENT_COUNTS => $this->eventCounts->value,
        ];
    }
}
