<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\MissedWeek\FixedPenaltyMissedWeek;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsFieldSizeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueRules;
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
        $lines = static fn (LeagueResolvedRules $rules): array => array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), LeagueRulesInWords::missedWeek($rules, self::WEEKS));

        self::assertSame(['league.rules.together.no_place'], $lines(self::rules(new TotalTimeScoring())));
        self::assertSame(['league.rules.together.zero'], $lines(self::rules(new PointsFieldSizeScoring())));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.weeks_needed_until_end'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 3])));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.weeks_needed'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 3, 'dropTiming' => 'every_week'])));
        self::assertSame(['league.rules.together.set_aside', 'league.rules.together.zero_missing'], $lines(self::rules(new PointsFieldSizeScoring(), countParams: ['n' => 3])));
        self::assertSame(['league.rules.missed_week.fixed_penalty.explain'], $lines(self::rules(new TotalTimeScoring(), missedWeek: new FixedPenaltyMissedWeek())));
        // Points give nothing for a week not played, whatever the rule
        self::assertSame(['league.rules.together.zero'], $lines(self::rules(new PointsFieldSizeScoring(), missedWeek: new FixedPenaltyMissedWeek())));
        // "Best 9" of five weeks is every week
        self::assertSame(['league.rules.together.no_place'], $lines(self::rules(new TotalTimeScoring(), countParams: ['n' => 9])));
    }

    /**
     * A league with no week yet: the sentences are about the season to come, never "All 0 weeks count"
     */
    public function testALeagueWithoutWeeks(): void
    {
        $inWords = self::getContainer()->get(LeagueRulesInWords::class);
        $count = static fn (null|int $n): array => ['key' => BestNCountPolicy::KEY, 'params' => ['n' => $n]];
        $keys = static fn (LeagueRules $rules): array => array_map(static fn (TranslatableMessage $line): string => $line->getMessage(), $inWords->together($rules, 0));

        self::assertSame(
            ['league.rules.scoring.total_time.explain', 'league.rules.count.best_n.explain_all', 'league.rules.together.no_place'],
            $keys(new LeagueRules()),
        );

        $bestFive = LeagueRules::fromArray(['count' => $count(5)]);
        self::assertSame(
            ['league.rules.scoring.total_time.explain', 'league.rules.count.best_n.explain_at_end', 'league.rules.together.set_aside', 'league.rules.together.weeks_needed_until_end'],
            $keys($bestFive),
        );
        self::assertSame(['%count%' => 5], $inWords->together($bestFive, 0)[3]->getParameters());

        foreach ([null, 5] as $n) {
            self::assertStringNotContainsString('.summary', $inWords->choices(LeagueRules::fromArray(['count' => $count($n)]), 0)[LeagueRules::COUNT][0]->getMessage());
        }
    }

    private function holds(LeagueResolvedRules $rules, string $combination): void
    {
        $said = [];

        foreach (LeagueRulesInWords::missedWeek($rules, self::WEEKS) as $line) {
            $said[str_starts_with($line->getMessage(), 'league.rules.together.') ? substr($line->getMessage(), 22) : 'own'] = $line->getParameters()['%count%'] ?? null;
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
