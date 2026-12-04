<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * How a league adds up (docs/features/leagues/README.md "Rules"), stored whole in `league.rules` (jsonb, `v: 1`) and never
 * filtered in SQL - a new setting needs no migration: fromArray() fills a key it does not find with its default.
 *
 * - `scoring`: the week value and the total (LeagueScoring).
 * - `countBest`: only the best N weeks count; null = all.
 * - `missedWeek`: what a counted week without a score is worth.
 * - `penaltySecondsPerPiece` / `penaliseFinishedMissing` / `order`: the round score of the event standings
 *   (StandingRules) - an unfinished round = the limit + the penalty per missing piece.
 * - `pointsTable`: points by place for `points_table`; null = DEFAULT_POINTS_TABLE.
 * - `tieBreak`, `groupRule` + `groupTopK` (the sides; null K = every team, `points_sum` only), `showVsExpected`,
 *   `showMostImproved` (award lines, never ranking inputs).
 */
final readonly class LeagueRules
{
    public const int VERSION = 1;
    public const int COUNT_BEST_MAX = 60;
    public const int POINTS_TABLE_MAX_LENGTH = 50;
    public const int POINTS_MAX = 10000;
    public const int GROUP_TOP_K_MAX = 50;
    /** @var list<int> */
    public const array DEFAULT_POINTS_TABLE = [25, 18, 15, 12, 10, 8, 6, 4, 2, 1];

    /**
     * @param null|list<int> $pointsTable
     *
     * @throws InvalidLeagueRules
     */
    public function __construct(
        public LeagueScoring $scoring = LeagueScoring::TotalTime,
        public null|int $countBest = null,
        public LeagueMissedWeek $missedWeek = LeagueMissedWeek::NotCounted,
        public int $penaltySecondsPerPiece = 0,
        public bool $penaliseFinishedMissing = false,
        public StandingOrder $order = StandingOrder::FinishedRoundsFirst,
        public null|array $pointsTable = null,
        public LeagueTieBreak $tieBreak = LeagueTieBreak::None,
        public LeagueGroupRule $groupRule = LeagueGroupRule::AvgTopK,
        public null|int $groupTopK = 5,
        public bool $showVsExpected = false,
        public bool $showMostImproved = false,
    ) {
        if ($countBest !== null && ($countBest < 1 || $countBest > self::COUNT_BEST_MAX)) {
            throw new InvalidLeagueRules('countBest', sprintf('Count the best 1..%d weeks, or all.', self::COUNT_BEST_MAX));
        }

        if ($penaltySecondsPerPiece < 0 || $penaltySecondsPerPiece > StandingRules::PENALTY_MAX) {
            throw new InvalidLeagueRules('penaltySecondsPerPiece', sprintf('The penalty per missing piece is 0..%d seconds.', StandingRules::PENALTY_MAX));
        }

        if ($pointsTable !== null) {
            self::checkPointsTable($pointsTable);
        }

        if ($groupTopK !== null && ($groupTopK < 1 || $groupTopK > self::GROUP_TOP_K_MAX)) {
            throw new InvalidLeagueRules('groupTopK', sprintf('A side counts its best 1..%d teams.', self::GROUP_TOP_K_MAX));
        }

        if ($groupTopK === null && $groupRule !== LeagueGroupRule::PointsSum) {
            throw new InvalidLeagueRules('groupTopK', 'Only the points rule of the sides can count every team.');
        }
    }

    /**
     * @param array<mixed> $data the stored jsonb (or an API body) - missing keys take their default
     *
     * @throws InvalidLeagueRules for a value of a wrong type or out of its range
     */
    public static function fromArray(array $data): self
    {
        $defaults = new self();

        return new self(
            scoring: self::enum($data, 'scoring', LeagueScoring::class) ?? $defaults->scoring,
            countBest: array_key_exists('countBest', $data) ? self::nullableInt($data, 'countBest') : $defaults->countBest,
            missedWeek: self::enum($data, 'missedWeek', LeagueMissedWeek::class) ?? $defaults->missedWeek,
            penaltySecondsPerPiece: self::nullableInt($data, 'penaltySecondsPerPiece') ?? $defaults->penaltySecondsPerPiece,
            penaliseFinishedMissing: self::bool($data, 'penaliseFinishedMissing') ?? $defaults->penaliseFinishedMissing,
            order: self::enum($data, 'order', StandingOrder::class) ?? $defaults->order,
            pointsTable: self::pointsTable($data),
            tieBreak: self::enum($data, 'tieBreak', LeagueTieBreak::class) ?? $defaults->tieBreak,
            groupRule: self::enum($data, 'groupRule', LeagueGroupRule::class) ?? $defaults->groupRule,
            groupTopK: array_key_exists('groupTopK', $data) ? self::nullableInt($data, 'groupTopK') : $defaults->groupTopK,
            showVsExpected: self::bool($data, 'showVsExpected') ?? $defaults->showVsExpected,
            showMostImproved: self::bool($data, 'showMostImproved') ?? $defaults->showMostImproved,
        );
    }

    /**
     * @return array{v: int, scoring: string, countBest: null|int, missedWeek: string, penaltySecondsPerPiece: int, penaliseFinishedMissing: bool, order: string, pointsTable: null|list<int>, tieBreak: string, groupRule: string, groupTopK: null|int, showVsExpected: bool, showMostImproved: bool}
     */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'scoring' => $this->scoring->value,
            'countBest' => $this->countBest,
            'missedWeek' => $this->missedWeek->value,
            'penaltySecondsPerPiece' => $this->penaltySecondsPerPiece,
            'penaliseFinishedMissing' => $this->penaliseFinishedMissing,
            'order' => $this->order->value,
            'pointsTable' => $this->pointsTable,
            'tieBreak' => $this->tieBreak->value,
            'groupRule' => $this->groupRule->value,
            'groupTopK' => $this->groupTopK,
            'showVsExpected' => $this->showVsExpected,
            'showMostImproved' => $this->showMostImproved,
        ];
    }

    /**
     * @return list<int>
     */
    public function effectivePointsTable(): array
    {
        return $this->pointsTable ?? self::DEFAULT_POINTS_TABLE;
    }

    /**
     * The round score rules of the event standings (StandingCalculator) - a league week never counts a round as a
     * no-show itself: a missed week is the league's own rule (`missedWeek`).
     */
    public function standingRules(): StandingRules
    {
        return new StandingRules($this->penaltySecondsPerPiece, $this->order, StandingMissing::Incomplete, $this->penaliseFinishedMissing);
    }

    /**
     * Whether the week values are times (lower is better) - the points and % modes are higher-is-better.
     */
    public function lowerIsBetter(): bool
    {
        return $this->scoring === LeagueScoring::TotalTime || $this->scoring === LeagueScoring::AverageTime;
    }

    /**
     * @param array<mixed> $pointsTable
     *
     * @throws InvalidLeagueRules
     */
    private static function checkPointsTable(array $pointsTable): void
    {
        if ($pointsTable === [] || count($pointsTable) > self::POINTS_TABLE_MAX_LENGTH || array_is_list($pointsTable) === false) {
            throw new InvalidLeagueRules('pointsTable', sprintf('A points table has 1..%d places.', self::POINTS_TABLE_MAX_LENGTH));
        }

        $previous = null;

        foreach ($pointsTable as $points) {
            if (!is_int($points) || $points < 0 || $points > self::POINTS_MAX) {
                throw new InvalidLeagueRules('pointsTable', sprintf('Points are whole numbers 0..%d.', self::POINTS_MAX));
            }

            if ($previous !== null && $points > $previous) {
                throw new InvalidLeagueRules('pointsTable', 'A lower place never gets more points than a higher one.');
            }

            $previous = $points;
        }
    }

    /**
     * @template T of \BackedEnum
     *
     * @param array<mixed> $data
     * @param class-string<T> $enum
     *
     * @return null|T
     *
     * @throws InvalidLeagueRules
     */
    private static function enum(array $data, string $key, string $enum): null|\BackedEnum
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }

        $value = $data[$key];
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        return $case ?? throw new InvalidLeagueRules($key, sprintf('Unknown value of %s.', $key));
    }

    /**
     * @param array<mixed> $data
     *
     * @throws InvalidLeagueRules
     */
    private static function nullableInt(array $data, string $key): null|int
    {
        $value = $data[$key] ?? null;

        if ($value === null || is_int($value)) {
            return $value;
        }

        throw new InvalidLeagueRules($key, sprintf('%s is a whole number.', $key));
    }

    /**
     * @param array<mixed> $data
     *
     * @throws InvalidLeagueRules
     */
    private static function bool(array $data, string $key): null|bool
    {
        $value = $data[$key] ?? null;

        if ($value === null || is_bool($value)) {
            return $value;
        }

        throw new InvalidLeagueRules($key, sprintf('%s is true or false.', $key));
    }

    /**
     * @param array<mixed> $data
     *
     * @return null|list<int>
     *
     * @throws InvalidLeagueRules
     */
    private static function pointsTable(array $data): null|array
    {
        $value = $data['pointsTable'] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_array($value)) {
            throw new InvalidLeagueRules('pointsTable', 'The points table is a list of whole numbers.');
        }

        self::checkPointsTable($value);

        /** @var list<int> $value */
        return $value;
    }
}
