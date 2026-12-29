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
 * - `awards` (LeagueAward): the award lines that are on (never ranking inputs);
 * - `overall` (LeagueOverallRule): one more table across the divisions (moving-divisions.md Part 3) - stored only when
 *   not `none`, so a league that sets nothing stores exactly what it did.
 *
 * The round score is the event standings' (StandingRules - a closed fact): `penaltySecondsPerPiece`,
 * `penaliseFinishedMissing`, `order`.
 *
 * Plain settings of divisions (moving-divisions.md Part 1, closed facts): `divisionsFrom` (LeagueDivisionsFrom) and
 * `divisionTables` (LeagueDivisionTables) - stored only when not the default, so a league that sets nothing stores and
 * renders exactly as before. Read leniently: an unknown stored value is the default, named in `unreadSettings`
 * (LeagueRulesResolver warns `unknown_rule`, LeagueRulesValidator refuses to store it).
 *
 * `seasonWord` (LeagueSeasonWord, moving-divisions.md Part 4) - what one date of the season is called: stored only when
 * `round`, read leniently like the settings of divisions.
 *
 * Sides ranked on their own and the table of everybody (side-tables.md): `sideTables` (LeagueSideTables, a plain setting)
 * and the family `everybody` (LeagueEverybodyRule) - each stored only when not the default.
 *
 * Points per division (moving-divisions.md Part 2): `divisionScoring` = `{"<league division id>": {<params of the
 * league's scoring mode>}}` - one mode for the whole league, its params per division (a division not named scores with
 * the league's). Stored only when set; choosing another scoring mode clears it (withChoice()). Read leniently: a wrong
 * shape is no division params, named in `unreadSettings`; LeagueRulesValidator checks each division's params against the
 * mode, LeagueRulesResolver drops a division that no longer exists.
 *
 * Points by the place in the whole round (moving-divisions.md Part 7): `pointsFrom` (LeaguePointsFrom) - stored only when
 * `whole_round`, read leniently; never together with `divisionScoring` (one list for everybody - LeagueRulesValidator).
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
    public const string DIVISIONS_FROM = 'divisionsFrom';
    public const string DIVISION_TABLES = 'divisionTables';
    public const string DIVISION_SCORING = 'divisionScoring';
    public const string POINTS_FROM = 'pointsFrom';
    public const string OVERALL = 'overall';
    public const string SEASON_WORD = 'seasonWord';
    public const string SIDE_TABLES = 'sideTables';
    public const string EVERYBODY = 'everybody';

    public const string DEFAULT_SCORING = 'total_time';
    public const string DEFAULT_COUNT = 'best_n';
    public const string DEFAULT_MISSED_WEEK = 'not_counted';
    public const string DEFAULT_SIDES = 'sum_top_equal';
    public const string DEFAULT_OVERALL = 'none';
    public const string DEFAULT_EVERYBODY = 'none';

    /**
     * @param list<LeagueRuleChoice> $tieBreaks in order
     * @param list<LeagueRuleChoice> $awards
     * @param list<string> $unreadSettings plain settings whose stored value this code does not know (read as the default)
     * @param array<string, array<string, mixed>> $divisionScoring league division id => the scoring mode's params for it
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
        public LeagueDivisionsFrom $divisionsFrom = LeagueDivisionsFrom::Team,
        public LeagueDivisionTables $divisionTables = LeagueDivisionTables::PlayedHere,
        public array $unreadSettings = [],
        public array $divisionScoring = [],
        public LeagueRuleChoice $overall = new LeagueRuleChoice(self::DEFAULT_OVERALL),
        public LeagueSeasonWord $seasonWord = LeagueSeasonWord::Week,
        public LeagueSideTables $sideTables = LeagueSideTables::Together,
        public LeagueRuleChoice $everybody = new LeagueRuleChoice(self::DEFAULT_EVERYBODY),
        public LeaguePointsFrom $pointsFrom = LeaguePointsFrom::Division,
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

        // Plain settings of divisions: never a refusal on read - an unknown value is the default, and said
        $unread = [];
        $divisionsFrom = $data[self::DIVISIONS_FROM] ?? null;
        $divisionTables = $data[self::DIVISION_TABLES] ?? null;
        $divisionsFromValue = is_string($divisionsFrom) ? LeagueDivisionsFrom::tryFrom($divisionsFrom) : null;
        $divisionTablesValue = is_string($divisionTables) ? LeagueDivisionTables::tryFrom($divisionTables) : null;

        if ($divisionsFrom !== null && $divisionsFromValue === null) {
            $unread[] = self::DIVISIONS_FROM;
        }

        if ($divisionTables !== null && $divisionTablesValue === null) {
            $unread[] = self::DIVISION_TABLES;
        }

        $seasonWord = $data[self::SEASON_WORD] ?? null;
        $seasonWordValue = is_string($seasonWord) ? LeagueSeasonWord::tryFrom($seasonWord) : null;

        if ($seasonWord !== null && $seasonWordValue === null) {
            $unread[] = self::SEASON_WORD;
        }

        $sideTables = $data[self::SIDE_TABLES] ?? null;
        $sideTablesValue = is_string($sideTables) ? LeagueSideTables::tryFrom($sideTables) : null;

        if ($sideTables !== null && $sideTablesValue === null) {
            $unread[] = self::SIDE_TABLES;
        }

        $pointsFrom = $data[self::POINTS_FROM] ?? null;
        $pointsFromValue = is_string($pointsFrom) ? LeaguePointsFrom::tryFrom($pointsFrom) : null;

        if ($pointsFrom !== null && $pointsFromValue === null) {
            $unread[] = self::POINTS_FROM;
        }

        $divisionScoring = self::readDivisionScoring($data[self::DIVISION_SCORING] ?? []);

        if ($divisionScoring === null) {
            $unread[] = self::DIVISION_SCORING;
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
            divisionsFrom: $divisionsFromValue ?? $defaults->divisionsFrom,
            divisionTables: $divisionTablesValue ?? $defaults->divisionTables,
            unreadSettings: $unread,
            divisionScoring: $divisionScoring ?? [],
            overall: array_key_exists(self::OVERALL, $data) ? LeagueRuleChoice::fromArray($data[self::OVERALL], self::OVERALL) : $defaults->overall,
            seasonWord: $seasonWordValue ?? $defaults->seasonWord,
            sideTables: $sideTablesValue ?? $defaults->sideTables,
            everybody: array_key_exists(self::EVERYBODY, $data) ? LeagueRuleChoice::fromArray($data[self::EVERYBODY], self::EVERYBODY) : $defaults->everybody,
            pointsFrom: $pointsFromValue ?? $defaults->pointsFrom,
        );
    }

    /**
     * @return array{v: int, scoring: array{key: string, params: array<string, mixed>}, count: array{key: string, params: array<string, mixed>}, missedWeek: array{key: string, params: array<string, mixed>}, tieBreaks: list<array{key: string, params: array<string, mixed>}>, sides: array{key: string, params: array<string, mixed>}, awards: list<array{key: string, params: array<string, mixed>}>, penaltySecondsPerPiece: int, penaliseFinishedMissing: bool, order: string, divisionsFrom?: string, divisionTables?: string, divisionScoring?: array<string, array<string, mixed>>, overall?: array{key: string, params: array<string, mixed>}, seasonWord?: string, sideTables?: string, everybody?: array{key: string, params: array<string, mixed>}, pointsFrom?: string}
     */
    public function toArray(): array
    {
        $stored = [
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

        // Only what is not the default - a league that sets nothing stores exactly what it did
        if ($this->divisionsFrom !== LeagueDivisionsFrom::Team) {
            $stored[self::DIVISIONS_FROM] = $this->divisionsFrom->value;
        }

        if ($this->divisionTables !== LeagueDivisionTables::PlayedHere) {
            $stored[self::DIVISION_TABLES] = $this->divisionTables->value;
        }

        if ($this->divisionScoring !== []) {
            $stored[self::DIVISION_SCORING] = $this->divisionScoring;
        }

        if ($this->overall->key !== self::DEFAULT_OVERALL) {
            $stored[self::OVERALL] = $this->overall->toArray();
        }

        if ($this->seasonWord !== LeagueSeasonWord::Week) {
            $stored[self::SEASON_WORD] = $this->seasonWord->value;
        }

        if ($this->sideTables !== LeagueSideTables::Together) {
            $stored[self::SIDE_TABLES] = $this->sideTables->value;
        }

        if ($this->everybody->key !== self::DEFAULT_EVERYBODY) {
            $stored[self::EVERYBODY] = $this->everybody->toArray();
        }

        if ($this->pointsFrom !== LeaguePointsFrom::Division) {
            $stored[self::POINTS_FROM] = $this->pointsFrom->value;
        }

        return $stored;
    }

    /**
     * The same rules with the plain settings of divisions swapped (moving-divisions.md Part 1).
     */
    public function withDivisionSettings(LeagueDivisionsFrom $divisionsFrom, LeagueDivisionTables $divisionTables): self
    {
        return clone($this, ['divisionsFrom' => $divisionsFrom, 'divisionTables' => $divisionTables, 'unreadSettings' => []]);
    }

    /**
     * The same rules with the scoring params per division swapped (moving-divisions.md Part 2) - empty = every division
     * scores with the league's params.
     *
     * @param array<string, array<string, mixed>> $divisionScoring league division id => params
     */
    public function withDivisionScoring(array $divisionScoring): self
    {
        return clone($this, ['divisionScoring' => $divisionScoring]);
    }

    /**
     * The same rules with the points given by the place in the division or in the whole round (moving-divisions.md Part 7).
     */
    public function withPointsFrom(LeaguePointsFrom $pointsFrom): self
    {
        return clone($this, ['pointsFrom' => $pointsFrom]);
    }

    /**
     * The same rules with another word for one date of the season (moving-divisions.md Part 4).
     */
    public function withSeasonWord(LeagueSeasonWord $seasonWord): self
    {
        return clone($this, ['seasonWord' => $seasonWord]);
    }

    /**
     * The same rules with the sides ranked together or each on its own (side-tables.md).
     */
    public function withSideTables(LeagueSideTables $sideTables): self
    {
        return clone($this, ['sideTables' => $sideTables]);
    }

    /**
     * The rules of the table of everybody (side-tables.md): one field, no divisions - the rest is the league's.
     */
    public function forEverybody(LeagueRuleChoice $scoring, LeagueRuleChoice $count): self
    {
        return clone($this, [
            'scoring' => $scoring,
            'count' => $count,
            'divisionsFrom' => LeagueDivisionsFrom::Team,
            'divisionScoring' => [],
            'pointsFrom' => LeaguePointsFrom::Division,
            'overall' => new LeagueRuleChoice(self::DEFAULT_OVERALL),
        ]);
    }

    /**
     * Whether a result's division is the one its entry had at the event (moving-divisions.md Part 1).
     */
    public function divisionsFromEvent(): bool
    {
        return $this->divisionsFrom === LeagueDivisionsFrom::Event;
    }

    /**
     * The same rules with one single-choice family (scoring, count, missedWeek, sides, overall, everybody) swapped - LeagueRulesValidator
     * stores the normalised params, LeagueRulesResolver falls back to a default. Another scoring mode clears the params
     * per division (they are the old mode's).
     */
    public function withChoice(string $family, LeagueRuleChoice $choice): self
    {
        $changes = match ($family) {
            self::SCORING => ['scoring' => $choice] + ($choice->key !== $this->scoring->key ? ['divisionScoring' => []] : []),
            self::COUNT => ['count' => $choice],
            self::MISSED_WEEK => ['missedWeek' => $choice],
            self::SIDES => ['sides' => $choice],
            self::OVERALL => ['overall' => $choice],
            self::EVERYBODY => ['everybody' => $choice],
            default => [],
        };

        return clone($this, $changes);
    }

    /**
     * The same rules with one list family (tieBreaks, awards) swapped.
     *
     * @param list<LeagueRuleChoice> $choices
     */
    public function withList(string $family, array $choices): self
    {
        self::checkList($choices, $family, $family === self::AWARDS ? self::AWARDS_MAX : self::TIE_BREAKS_MAX);

        return match ($family) {
            self::TIE_BREAKS => clone($this, ['tieBreaks' => $choices]),
            self::AWARDS => clone($this, ['awards' => $choices]),
            default => $this,
        };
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
     * The stored params per division - null for a shape this code cannot read (an object of objects keyed by id).
     *
     * @return null|array<string, array<string, mixed>>
     */
    private static function readDivisionScoring(mixed $value): null|array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }

        $read = [];

        foreach ($value as $divisionId => $params) {
            if (!is_string($divisionId) || !is_array($params) || ($params !== [] && array_is_list($params))) {
                return null;
            }

            /** @var array<string, mixed> $params */
            $read[strtolower($divisionId)] = $params;
        }

        return $read;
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
