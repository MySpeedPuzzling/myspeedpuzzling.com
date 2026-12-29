<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesInWords;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\FixedPenaltyMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PercentOfBestScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueDivisionTables;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the league's pages say about a missed week is what the calculator does - for every registered scoring and
 * missed-week rule with every way of counting weeks (a new strategy is in by itself).
 */
final class LeagueRulesInWordsTest extends KernelTestCase
{
    use LeagueCalculatorTesting;

    private const int WEEKS = 5;

    public function testEveryCombinationSaysWhatTheCalculatorDoes(): void
    {
        $combinations = 0;

        foreach (self::getContainer()->get(LeagueScoringModes::class)->all() as $scoring) {
            foreach (self::getContainer()->get(LeagueMissedWeekRules::class)->all() as $missedWeek) {
                foreach ([null, 1, 3, 4, self::WEEKS, 9] as $n) {
                    foreach ([BestNCountPolicy::AT_END, BestNCountPolicy::EVERY_WEEK] as $dropTiming) {
                        foreach ([0, 2, 4] as $minWeeks) {
                            $rules = self::rules($scoring, countParams: ['n' => $n, 'dropTiming' => $dropTiming, 'minWeeks' => $minWeeks], missedWeek: $missedWeek);
                            $this->holds($rules, json_encode([$scoring->key(), $missedWeek->key(), $n, $dropTiming, $minWeeks], JSON_THROW_ON_ERROR));
                            $combinations++;
                        }
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(6 * 4 * 6 * 2 * 3, $combinations);
    }

    public function testTheSentencesOfTheUsualLeagues(): void
    {
        $lines = static fn (LeagueResolvedRules $rules): array => array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), LeagueRulesInWords::missedWeek($rules, self::WEEKS, RoundCategory::Duo));

        self::assertSame(['league.rules.together.no_place.duo'], $lines(self::rules(new TotalTimeScoring())));
        self::assertSame(['league.rules.together.zero'], $lines(self::rules(new PointsFieldSizeScoring())));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.weeks_needed_until_end.duo'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 3])));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.weeks_needed'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 3, 'dropTiming' => 'every_week'])));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.zero_missing'], $lines(self::rules(new PointsFieldSizeScoring(), countParams: ['n' => 3])));
        self::assertSame(['league.rules.missed_week.fixed_penalty.explain'], $lines(self::rules(new TotalTimeScoring(), missedWeek: new FixedPenaltyMissedWeek())));
        // Points give nothing for a week not played, whatever the rule
        self::assertSame(['league.rules.together.zero'], $lines(self::rules(new PointsFieldSizeScoring(), missedWeek: new FixedPenaltyMissedWeek())));
        // "Best 9" of five weeks is every week
        self::assertSame(['league.rules.together.no_place.duo'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 9])));
        // Who missed the week is the league's category: anyone of the players, a pair, a team
        foreach (RoundCategory::cases() as $category) {
            self::assertSame(['league.rules.together.no_place.' . $category->value], array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), LeagueRulesInWords::missedWeek(self::rules(new TotalTimeScoring()), self::WEEKS, $category)));
        }
    }

    /**
     * An unfinished puzzle, in every scoring mode there is (a new one is in by itself), with and without the penalty per
     * missing piece: on a night somebody finished and on one nobody did
     */
    public function testANightWithASubstituteIsSaidOnlyWhenItDoesNotCount(): void
    {
        $keys = static fn (LeagueResolvedRules $rules): array => array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), LeagueRulesInWords::substitute($rules));

        self::assertSame([], $keys(self::rules()));
        self::assertSame([], $keys(self::rules(countParams: ['substituteNights' => BestNCountPolicy::SUBSTITUTE_COUNTS])));
        self::assertSame(['league.rules.together.substitute_not_counted'], $keys(self::rules(countParams: ['substituteNights' => BestNCountPolicy::SUBSTITUTE_NOT_COUNTED])));
    }

    public function testAnUnfinishedPuzzleIsWorthWhatIsSaid(): void
    {
        $inWords = self::getContainer()->get(LeagueRulesInWords::class);
        $said = [];

        foreach (self::getContainer()->get(LeagueScoringModes::class)->all() as $scoring) {
            foreach ([0, 10] as $penalty) {
                $at = $scoring->key() . ' with ' . $penalty;
                $line = $inWords->unfinishedPuzzle(LeagueRules::fromArray(['scoring' => ['key' => $scoring->key(), 'params' => []], 'penaltySecondsPerPiece' => $penalty]));
                $said[$scoring->key()][$penalty] = $line === null ? null : substr($line->getMessage(), 22);

                foreach ([true, false] as $somebodyFinished) {
                    $cells = [
                        self::unfinished('w1', 'more', 400, penalty: $penalty),
                        self::unfinished('w1', 'less', 300, penalty: $penalty),
                        ...$somebodyFinished ? [self::done('w1', 'fast', 3000), self::done('w1', 'slow', 5300)] : [],
                    ];
                    $table = LeagueCalculator::compute(self::rules($scoring, penalty: $penalty), self::input(self::weeks(1), [self::team('fast'), self::team('slow'), self::team('more'), self::team('less')], $cells))->tables[0];
                    $value = static fn (string $team): null|int => self::row($table, $team)->cells['w1']->value;

                    match ($said[$scoring->key()][$penalty]) {
                        // Nothing to say: the time limit itself, no seconds added
                        null => self::assertSame([5400, 5400], [$value('more'), $value('less')], $at),
                        'unfinished_limit' => self::assertSame([5400 + 100 * $penalty, 5400 + 200 * $penalty], [$value('more'), $value('less')], $at),
                        'unfinished_zero' => self::assertSame([0, 0], [$value('more'), $value('less')], $at),
                        'unfinished_by_pieces' => self::assertGreaterThan($value('less'), $value('more'), $at),
                        default => self::fail($at),
                    };

                    if ($said[$scoring->key()][$penalty] === 'unfinished_by_pieces' && $somebodyFinished) {
                        self::assertGreaterThan($value('more'), $value('slow'), $at);
                    }
                }
            }
        }

        self::assertSame([
            TotalTimeScoring::KEY => [0 => null, 10 => 'unfinished_limit'],
            PointsFieldSizeScoring::KEY => [0 => 'unfinished_by_pieces', 10 => 'unfinished_by_pieces'],
            PercentOfBestScoring::KEY => [0 => 'unfinished_zero', 10 => 'unfinished_zero'],
        ], array_replace(array_flip([TotalTimeScoring::KEY, PointsFieldSizeScoring::KEY, PercentOfBestScoring::KEY]), array_intersect_key($said, array_flip([TotalTimeScoring::KEY, PointsFieldSizeScoring::KEY, PercentOfBestScoring::KEY]))));
    }

    /**
     * A league with no week yet: the sentences are about the season to come, never "All 0 weeks count"
     */
    public function testALeagueWithoutWeeks(): void
    {
        $inWords = self::getContainer()->get(LeagueRulesInWords::class);
        $count = static fn (null|int $n): array => ['key' => BestNCountPolicy::KEY, 'params' => ['n' => $n]];
        $keys = static fn (LeagueRules $rules): array => array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), $inWords->together($rules, 0, RoundCategory::Team));

        self::assertSame(
            ['league.rules.scoring.total_time.explain', 'league.rules.count.best_n.explain_all', 'league.rules.together.no_place.team'],
            $keys(new LeagueRules()),
        );

        $bestFive = LeagueRules::fromArray(['count' => $count(5)]);
        self::assertSame(
            ['league.rules.scoring.total_time.explain', 'league.rules.count.best_n.explain_at_end', 'league.rules.together.set_aside', 'league.rules.together.weeks_needed_until_end.team'],
            $keys($bestFive),
        );
        self::assertSame(['%count%' => 5], $inWords->together($bestFive, 0, RoundCategory::Team)[3]->getParameters());
        // With weeks the review says the total: "The best 5 of 7 weeks count - …"
        $ofSeven = $inWords->together($bestFive, 7, RoundCategory::Team)[1];
        self::assertSame('league.rules.count.best_n.explain_at_end_of', $ofSeven->getMessage());
        self::assertSame(['%n%' => 5, '%count%' => 5, '%total%' => 7], $ofSeven->getParameters());

        foreach ([null, 5] as $n) {
            self::assertStringNotContainsString('.summary', $inWords->choices(LeagueRules::fromArray(['count' => $count($n)]), 0)[LeagueRules::COUNT][0]->getMessage());
        }
    }

    /**
     * Divisions from the event: one sentence that a night counts where it was played, one for what the tables show - and
     * each is what the calculator does with a player who moved from `b` to `a` after week 1 (moving-divisions.md Part 1)
     */
    public function testDivisionsFromTheEventSayWhatTheTablesShow(): void
    {
        $inWords = self::getContainer()->get(LeagueRulesInWords::class);
        $keys = static fn (LeagueRules $rules, RoundCategory $category): array => array_values(array_filter(
            array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), $inWords->together($rules, self::WEEKS, $category)),
            static fn (string $key): bool => str_contains($key, 'division'),
        ));

        self::assertSame([], $keys(new LeagueRules(), RoundCategory::Solo), 'divisions from the team: nothing to say');

        foreach (RoundCategory::cases() as $category) {
            foreach (LeagueDivisionTables::cases() as $tables) {
                self::assertSame([
                    'league.rules.together.divisions_from_event.' . $category->value,
                    'league.rules.together.division_tables.' . $tables->value . '.' . $category->value,
                ], $keys((new LeagueRules())->withDivisionSettings(LeagueDivisionsFrom::Event, $tables), $category));
            }
        }

        // The mover: week 1 in b, week 2 in a, is in a now
        $input = self::input(self::weeks(2), [self::team('mover', 'a'), self::team('stays', 'b')], [
            self::done('w1', 'mover', 3000, round: 'w1-night', division: 'b'),
            self::done('w1', 'stays', 3100, round: 'w1-night', division: 'b'),
            self::done('w2', 'mover', 3200, round: 'w2-night', division: 'a'),
            self::done('w2', 'stays', 3300, round: 'w2-night', division: 'b'),
        ], ['a', 'b']);
        $tableRows = static function (LeagueDivisionTables $tables, string $division) use ($input): array {
            $rules = LeagueRulesInWordsTest::eventRules($tables);

            foreach (LeagueCalculator::compute($rules, $input)->tables as $table) {
                if ($table->divisionId === $division) {
                    return array_combine(array_map(static fn (LeagueRow $row): string => $row->entrantId, $table->rows), array_map(static fn (LeagueRow $row): null|int => $row->total, $table->rows));
                }
            }

            return [];
        };

        // "everyone who played in it, with what they scored there"
        self::assertSame(['stays' => 6400, 'mover' => 3000], $tableRows(LeagueDivisionTables::PlayedHere, 'b'));
        // "who plays in it now, with what they scored in it"
        self::assertSame(['stays' => 6400], $tableRows(LeagueDivisionTables::NowHere, 'b'));
        self::assertSame(['mover' => 3200], $tableRows(LeagueDivisionTables::NowHere, 'a'));
        // "who plays in it now, with every week wherever it was played"
        self::assertSame(['mover' => 6200], $tableRows(LeagueDivisionTables::NowAll, 'a'));
    }

    /**
     * Points per division (moving-divisions.md Part 2): a sentence per division, named, with its own table and what the
     * places after it get - and each holds against the calculator for places past the table, in both division modes.
     */
    public function testPointsPerDivisionSayEachDivisionsTableAndTheLaterPlaces(): void
    {
        $inWords = self::getContainer()->get(LeagueRulesInWords::class);
        $resolver = self::getContainer()->get(LeagueRulesResolver::class);
        $names = ['a' => 'Gold', 'b' => 'Silver'];
        $base = new LeagueRules(scoring: new LeagueRuleChoice('points_table', ['table' => [5, 3]]), count: new LeagueRuleChoice('best_n', ['n' => 1]));

        // Same points for every division: one sentence, as always
        self::assertSame('league.rules.scoring.points_table.explain', $inWords->together($base, self::WEEKS, RoundCategory::Solo, divisionNames: $names)[0]->getMessage());

        // By the place in the whole round: the same sentence and one more, only while there are divisions
        $whole = $base->withPointsFrom(LeaguePointsFrom::WholeRound);
        self::assertSame(['league.rules.scoring.points_table.explain', 'league.rules.together.points_whole_round'], array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), array_slice($inWords->together($whole, self::WEEKS, RoundCategory::Solo, divisionNames: $names), 0, 2)));
        self::assertNotContains('league.rules.together.points_whole_round', array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), $inWords->together($whole, self::WEEKS, RoundCategory::Solo)));
        self::assertSame('league_manage.rules.division_scoring.whole_now', $inWords->choices($whole, self::WEEKS)[LeagueRules::SCORING][1]->getMessage());

        foreach ([LeagueDivisionsFrom::Team, LeagueDivisionsFrom::Event] as $from) {
            foreach ([['last', 'zero'], ['zero', 'last'], ['last', 'last']] as [$goldLater, $silverLater]) {
                $rules = $base
                    ->withDivisionSettings($from, LeagueDivisionTables::PlayedHere)
                    ->withDivisionScoring(['a' => ['table' => [9, 7], 'afterTable' => $goldLater], 'b' => ['table' => [4, 2, 1], 'afterTable' => $silverLater]]);
                $lines = $inWords->together($rules, self::WEEKS, RoundCategory::Solo, divisionNames: $names);
                $at = $from->value . ' ' . $goldLater . '/' . $silverLater;

                $said = [];

                foreach (array_slice($lines, 0, 2) as $line) {
                    self::assertSame('league.rules.together.division_scoring', $line->getMessage(), $at);
                    $rule = $line->getParameters()['%rule%'];
                    self::assertInstanceOf(TranslatableMessage::class, $rule);
                    $division = $line->getParameters()['%division%'];
                    self::assertIsString($division);
                    $said[$division] = $rule->getParameters();
                }

                self::assertSame(['Gold', 'Silver'], array_keys($said), $at);
                self::assertSame('9, 7', $said['Gold']['%table%']);
                self::assertSame('4, 2, 1', $said['Silver']['%table%']);

                // Four players in each division: places 3 and 4 get what the sentence says (or 0 when it says nothing)
                $input = self::input(self::weeks(1), [
                    self::team('g1', 'a'), self::team('g2', 'a'), self::team('g3', 'a'), self::team('g4', 'a'),
                    self::team('s1', 'b'), self::team('s2', 'b'), self::team('s3', 'b'), self::team('s4', 'b'),
                ], [
                    self::done('w1', 'g1', 3000, round: 'w1-night', division: 'a'), self::done('w1', 'g2', 3100, round: 'w1-night', division: 'a'),
                    self::done('w1', 'g3', 3200, round: 'w1-night', division: 'a'), self::done('w1', 'g4', 3300, round: 'w1-night', division: 'a'),
                    self::done('w1', 's1', 3000, round: 'w1-night', division: 'b'), self::done('w1', 's2', 3100, round: 'w1-night', division: 'b'),
                    self::done('w1', 's3', 3200, round: 'w1-night', division: 'b'), self::done('w1', 's4', 3300, round: 'w1-night', division: 'b'),
                ], ['a', 'b']);
                $result = LeagueCalculator::compute($resolver->resolve($rules, ['a', 'b']), $input);

                self::assertSame($said['Gold']['%last%'] ?? 0, self::row(self::table($result, 'a'), 'g4')->cells['w1']->value, $at);
                self::assertSame(7, self::row(self::table($result, 'a'), 'g2')->cells['w1']->value, $at);
                self::assertSame($said['Silver']['%last%'] ?? 0, self::row(self::table($result, 'b'), 's4')->cells['w1']->value, $at);
                self::assertSame(1, self::row(self::table($result, 'b'), 's3')->cells['w1']->value, $at);
            }
        }

        // The settings' summary of the choice says the divisions have their own
        $own = $inWords->choices($base->withDivisionScoring(['a' => ['table' => [1]]]), self::WEEKS)[LeagueRules::SCORING];
        self::assertSame(['league.rules.scoring.points_table.name', 'league_manage.rules.division_scoring.now'], array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), $own));
    }

    public static function eventRules(LeagueDivisionTables $tables): LeagueResolvedRules
    {
        $rules = self::rules();

        return new LeagueResolvedRules($rules->scoring, $rules->count, $rules->missedWeek, $rules->tieBreaks, $rules->sides, $rules->awards, $rules->roundRules, divisionsFrom: LeagueDivisionsFrom::Event, divisionTables: $tables);
    }

    private function holds(LeagueResolvedRules $rules, string $combination): void
    {
        $said = [];

        foreach (LeagueRulesInWords::missedWeek($rules, self::WEEKS, RoundCategory::Solo) as $line) {
            // "no_place.solo" says what "no_place" does for every category
            $said[str_starts_with($line->getMessage(), 'league.rules.together.') ? (string) preg_replace('/\.(solo|duo|team)$/', '', substr($line->getMessage(), 22)) : 'own'] = $line->getParameters()['%count%'] ?? null;
        }

        // Once the season is over and before its last week: a team that played `$played` of the weeks counted so far
        foreach ([self::WEEKS, self::WEEKS - 1] as $counted) {
            for ($played = 1; $played <= $counted; $played++) {
                $row = self::rowOf($rules, $counted, $played);
                $over = $counted === self::WEEKS;
                $at = sprintf('%s, %d of %d weeks', $combination, $played, $counted);
                $noPlace = match (true) {
                    array_key_exists('no_place', $said) => $played < $counted,
                    $over => $played < max($said['weeks_needed'] ?? 0, $said['weeks_needed_until_end'] ?? 0),
                    array_key_exists('weeks_needed_until_end', $said) => $played < $counted,
                    default => false,
                };

                // "At the end of the season a team needs N weeks" says nothing about the weeks before
                if ($over || array_key_exists('weeks_needed', $said) === false) {
                    self::assertSame($noPlace || $played < ($said['min_weeks'] ?? 0), $row->rank === null, $at);
                }

                $this->missedWeeksAreWorth($said, $row, $played, $over, $at);
            }
        }
    }

    /**
     * @param array<string, mixed> $said
     */
    private function missedWeeksAreWorth(array $said, LeagueRow $row, int $played, bool $over, string $at): void
    {
        $missed = array_filter($row->cells, static fn (int|string $weekId): bool => (int) substr((string) $weekId, 1) > $played, ARRAY_FILTER_USE_KEY);
        $missed = array_filter($missed, static fn ($cell): bool => $cell->status !== LeagueCellStatus::NotCounted);
        $playedSetAside = count(array_filter($row->cells, static fn ($cell): bool => $cell->dropped)) - count(array_filter($missed, static fn ($cell): bool => $cell->dropped));
        $missedKept = array_filter($missed, static fn ($cell): bool => $cell->value !== null && $cell->dropped === false);

        foreach ($missed as $cell) {
            match (true) {
                array_key_exists('own', $said) => self::assertGreaterThan(0, $cell->value, $at),
                array_key_exists('zero', $said) => self::assertSame([0, false], [$cell->value, $cell->dropped], $at),
                default => self::assertContains($cell->value, [null, 0], $at),
            };
        }

        if ($over === false) {
            return;
        }

        if (array_key_exists('set_aside', $said) && $missed !== [] && $playedSetAside > 0) {
            // A played week is set aside only once every missed one is
            self::assertSame([], $missedKept, $at);
        }

        if (array_key_exists('zero_missing', $said)) {
            self::assertIsInt($said['zero_missing']);
            self::assertCount(max(0, $said['zero_missing'] - $played), $missedKept, $at);
        }
    }

    private static function rowOf(LeagueResolvedRules $rules, int $counted, int $played): LeagueRow
    {
        $cells = [];
        $limits = [];

        for ($week = 1; $week <= $counted; $week++) {
            $limits[LeagueInput::weekDivisionKey('w' . $week, null)] = new LeagueWeekLimit(90, 500);
            $cells[] = self::done('w' . $week, 'first', 3000 + $week);
            $cells[] = self::done('w' . $week, 'second', 4000 + $week);

            if ($week <= $played) {
                $cells[] = self::done('w' . $week, 'asked', 3500 + $week);
            }
        }

        $result = LeagueCalculator::compute($rules, self::input(self::weeks(self::WEEKS, $counted), [self::team('first'), self::team('second'), self::team('asked')], $cells, limits: $limits));

        foreach ($result->tables[0]->rows as $row) {
            if ($row->entrantId === 'asked') {
                return $row;
            }
        }

        self::fail('the team has no row');
    }
}
