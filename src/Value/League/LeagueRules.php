<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRules;

/**
 * How a league adds up (docs/features/leagues/README.md "Rules", J20), stored whole in `league.rules` (jsonb, `v: 1`)
 * and never filtered in SQL. Every rule family is an open strategy chosen by key (LeagueRuleChoice) - the meaning and
 * the params' validation live in the strategies (src/Services/Leagues/Rules/), so a new approach needs no migration
 * and no change here:
 *
 * - `scoring` (LeagueScoringMode): the week value, the total and its direction;
 * - `count` (LeagueCountPolicy): which weeks count - best N, when the others drop, minimum weeks to be ranked;
 * - `missedWeek` (LeagueMissedWeekRule): what a counted week without a score is worth;
 * - `tieBreaks` (LeagueTieBreak): an ordered list, empty = equal totals share a place;
 * - `sides` (LeagueSideRule): how the sides (league groups) score;
 * - `awards` (LeagueAward): the award lines that are on (never ranking inputs).
 *
 * The round score is the event standings' (StandingRules - a closed fact): `penaltySecondsPerPiece`,
 * `penaliseFinishedMissing`, `order`.
 *
 * Pure: fromArray() checks the shape only and keeps keys and params as stored (a strategy removed since is read as the
 * family default by LeagueRulesResolver, with an organiser warning); LeagueRulesValidator checks them against the
 * registered strategies in the handlers that write them.
 */
final readonly class LeagueRules
{
    public const int VERSION = 1;
    public const int TIE_BREAKS_MAX = 5;
    public const int AWARDS_MAX = 10;

    public const string SCORING = 'scoring';
    public const string COUNT = 'count';
    public const string MISSED_WEEK = 'missedWeek';
    public const string TIE_BREAKS = 'tieBreaks';
    public const string SIDES = 'sides';
    public const string AWARDS = 'awards';

    public const string DEFAULT_SCORING = 'total_time';
    public const string DEFAULT_COUNT = 'best_n';
    public const string DEFAULT_MISSED_WEEK = 'not_counted';
    public const string DEFAULT_SIDES = 'sum_top_equal';

    /**
     * @param list<LeagueRuleChoice> $tieBreaks in order
     * @param list<LeagueRuleChoice> $awards
     *
     * @throws InvalidLeagueRules
     */
    public function __construct(
        public LeagueRuleChoice $scoring = new LeagueRuleChoice(self::DEFAULT_SCORING),
        public LeagueRuleChoice $count = new LeagueRuleChoice(self::DEFAULT_COUNT),
        public LeagueRuleChoice $missedWeek = new LeagueRuleChoice(self::DEFAULT_MISSED_WEEK),
        public array $tieBreaks = [],
        public LeagueRuleChoice $sides = new LeagueRuleChoice(self::DEFAULT_SIDES),
        public array $awards = [],
        public int $penaltySecondsPerPiece = 0,
        public bool $penaliseFinishedMissing = false,
        public StandingOrder $order = StandingOrder::FinishedRoundsFirst,
        // The stored document's `v` (missing = 1). A newer one than VERSION (a later deploy wrote it) is read as far as
        // this code understands it - LeagueRulesResolver warns, LeagueRulesValidator refuses to store it.
        public int $version = self::VERSION,
    ) {
        if ($version < 1) {
            throw new InvalidLeagueRules('v', 'v is a whole number from 1.');
        }

        if ($penaltySecondsPerPiece < 0 || $penaltySecondsPerPiece > StandingRules::PENALTY_MAX) {
            throw new InvalidLeagueRules('penaltySecondsPerPiece', sprintf('The penalty per missing piece is 0..%d seconds.', StandingRules::PENALTY_MAX));
        }

        self::checkList($tieBreaks, self::TIE_BREAKS, self::TIE_BREAKS_MAX);
        self::checkList($awards, self::AWARDS, self::AWARDS_MAX);
    }

    /**
     * @param array<mixed> $data the stored jsonb (or an API body) - a missing family takes its default
     *
     * @throws InvalidLeagueRules for a wrong shape
     */
    public static function fromArray(array $data): self
    {
        $defaults = new self();
        $order = $data['order'] ?? null;
        $version = $data['v'] ?? 1;

        if (!is_int($version)) {
            throw new InvalidLeagueRules('v', 'v is a whole number.');
        }

        // An upgrade step from an older `v` goes here (v1 is the first)

        $penalty = $data['penaltySecondsPerPiece'] ?? $defaults->penaltySecondsPerPiece;
        $penaliseFinishedMissing = $data['penaliseFinishedMissing'] ?? $defaults->penaliseFinishedMissing;

        if (!is_int($penalty)) {
            throw new InvalidLeagueRules('penaltySecondsPerPiece', 'penaltySecondsPerPiece is a whole number.');
        }

        if (!is_bool($penaliseFinishedMissing)) {
            throw new InvalidLeagueRules('penaliseFinishedMissing', 'penaliseFinishedMissing is true or false.');
        }

        return new self(
            scoring: array_key_exists(self::SCORING, $data) ? LeagueRuleChoice::fromArray($data[self::SCORING], self::SCORING) : $defaults->scoring,
            count: array_key_exists(self::COUNT, $data) ? LeagueRuleChoice::fromArray($data[self::COUNT], self::COUNT) : $defaults->count,
            missedWeek: array_key_exists(self::MISSED_WEEK, $data) ? LeagueRuleChoice::fromArray($data[self::MISSED_WEEK], self::MISSED_WEEK) : $defaults->missedWeek,
            tieBreaks: self::choices($data, self::TIE_BREAKS),
            sides: array_key_exists(self::SIDES, $data) ? LeagueRuleChoice::fromArray($data[self::SIDES], self::SIDES) : $defaults->sides,
            awards: self::choices($data, self::AWARDS),
            penaltySecondsPerPiece: $penalty,
            penaliseFinishedMissing: $penaliseFinishedMissing,
            order: $order === null ? $defaults->order : (is_string($order) ? StandingOrder::tryFrom($order) : null) ?? throw new InvalidLeagueRules('order', 'Unknown value of order.'),
            version: $version,
        );
    }

    /**
     * @return array{v: int, scoring: array{key: string, params: array<string, mixed>}, count: array{key: string, params: array<string, mixed>}, missedWeek: array{key: string, params: array<string, mixed>}, tieBreaks: list<array{key: string, params: array<string, mixed>}>, sides: array{key: string, params: array<string, mixed>}, awards: list<array{key: string, params: array<string, mixed>}>, penaltySecondsPerPiece: int, penaliseFinishedMissing: bool, order: string}
     */
    public function toArray(): array
    {
        return [
            'v' => $this->version,
            self::SCORING => $this->scoring->toArray(),
            self::COUNT => $this->count->toArray(),
            self::MISSED_WEEK => $this->missedWeek->toArray(),
            self::TIE_BREAKS => array_map(static fn (LeagueRuleChoice $choice): array => $choice->toArray(), $this->tieBreaks),
            self::SIDES => $this->sides->toArray(),
            self::AWARDS => array_map(static fn (LeagueRuleChoice $choice): array => $choice->toArray(), $this->awards),
            'penaltySecondsPerPiece' => $this->penaltySecondsPerPiece,
            'penaliseFinishedMissing' => $this->penaliseFinishedMissing,
            'order' => $this->order->value,
        ];
    }

    /**
     * The same rules with one single-choice family (scoring, count, missedWeek, sides) swapped - LeagueRulesValidator
     * stores the normalised params, LeagueRulesResolver falls back to a default.
     */
    public function withChoice(string $family, LeagueRuleChoice $choice): self
    {
        return new self(
            scoring: $family === self::SCORING ? $choice : $this->scoring,
            count: $family === self::COUNT ? $choice : $this->count,
            missedWeek: $family === self::MISSED_WEEK ? $choice : $this->missedWeek,
            tieBreaks: $this->tieBreaks,
            sides: $family === self::SIDES ? $choice : $this->sides,
            awards: $this->awards,
            penaltySecondsPerPiece: $this->penaltySecondsPerPiece,
            penaliseFinishedMissing: $this->penaliseFinishedMissing,
            order: $this->order,
            version: $this->version,
        );
    }

    /**
     * The same rules with one list family (tieBreaks, awards) swapped.
     *
     * @param list<LeagueRuleChoice> $choices
     */
    public function withList(string $family, array $choices): self
    {
        return new self(
            scoring: $this->scoring,
            count: $this->count,
            missedWeek: $this->missedWeek,
            tieBreaks: $family === self::TIE_BREAKS ? $choices : $this->tieBreaks,
            sides: $this->sides,
            awards: $family === self::AWARDS ? $choices : $this->awards,
            penaltySecondsPerPiece: $this->penaltySecondsPerPiece,
            penaliseFinishedMissing: $this->penaliseFinishedMissing,
            order: $this->order,
            version: $this->version,
        );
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
     * @param array<mixed> $choices
     *
     * @throws InvalidLeagueRules
     */
    private static function checkList(array $choices, string $field, int $max): void
    {
        if (!array_is_list($choices) || count($choices) > $max) {
            throw new InvalidLeagueRules($field, sprintf('%s is a list of up to %d rules.', $field, $max));
        }

        $keys = [];

        foreach ($choices as $choice) {
            if (!$choice instanceof LeagueRuleChoice) {
                throw new InvalidLeagueRules($field, sprintf('%s is a list of rules.', $field));
            }

            if (isset($keys[$choice->key])) {
                throw new InvalidLeagueRules($field, sprintf('%s names %s twice.', $field, $choice->key));
            }

            $keys[$choice->key] = true;
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<LeagueRuleChoice>
     *
     * @throws InvalidLeagueRules
     */
    private static function choices(array $data, string $field): array
    {
        $value = $data[$field] ?? [];

        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidLeagueRules($field, sprintf('%s is a list of rules.', $field));
        }

        return array_map(static fn (mixed $item): LeagueRuleChoice => LeagueRuleChoice::fromArray($item, $field), $value);
    }
}
