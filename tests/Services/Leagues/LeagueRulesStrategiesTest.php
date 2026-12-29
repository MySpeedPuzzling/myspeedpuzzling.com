<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\UnknownLeagueRule;
use SpeedPuzzling\Web\Results\League\LeagueDivisionInput;
use SpeedPuzzling\Web\Results\League\LeagueEntrantInput;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueTotalContext;
use SpeedPuzzling\Web\Results\League\LeagueWeekInput;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueOverallRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\PointsTableScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\SumTopEqualSides;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The open rule families (J20): registries filled from the tags, the defaults F ships, validation by the strategies
 * on write and the default with a warning on read.
 */
final class LeagueRulesStrategiesTest extends KernelTestCase
{
    public function testTheRegistriesHoldTheDefaults(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertTrue($container->get(LeagueScoringModes::class)->has(LeagueRules::DEFAULT_SCORING));
        self::assertTrue($container->get(LeagueCountPolicies::class)->has(LeagueRules::DEFAULT_COUNT));
        self::assertTrue($container->get(LeagueMissedWeekRules::class)->has(LeagueRules::DEFAULT_MISSED_WEEK));
        self::assertTrue($container->get(LeagueSideRules::class)->has(LeagueRules::DEFAULT_SIDES));
        self::assertFalse($container->get(LeagueScoringModes::class)->has('nope'));

        $this->expectException(UnknownLeagueRule::class);
        $container->get(LeagueScoringModes::class)->get('nope');
    }

    public function testEveryStrategyIsTranslatedInEveryLocale(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $translator = $container->get('translator');
        /** @var list<LeagueRule> $rules */
        $rules = [
            ...$container->get(LeagueScoringModes::class)->all(),
            ...$container->get(LeagueCountPolicies::class)->all(),
            ...$container->get(LeagueMissedWeekRules::class)->all(),
            ...$container->get(LeagueTieBreaks::class)->all(),
            ...$container->get(LeagueSideRules::class)->all(),
            ...$container->get(LeagueAwards::class)->all(),
            ...$container->get(LeagueOverallRules::class)->all(),
        ];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);

            foreach ($rules as $rule) {
                $prefix = $rule->translationPrefix();
                $keys = [$rule->nameKey(), $rule->helpKey()];
                self::assertStringStartsWith($prefix . '.', $rule->nameKey());

                foreach ($rule->paramsSchema() as $param) {
                    $keys[] = $prefix . '.params.' . $param->name;

                    if ($param->withHelp) {
                        $keys[] = $prefix . '.params_help.' . $param->name;
                    }

                    foreach ($param->choices as $choice) {
                        $keys[] = $prefix . '.choices.' . $param->name . '.' . $choice;
                    }
                }

                // Every explain variant: the defaults, then each param at each of its choices / its null and its minimum
                foreach (self::paramVariants($rule) as $params) {
                    $keys[] = $rule->explain($rule->validate($params))->getMessage();
                }

                foreach (array_unique($keys) as $key) {
                    self::assertTrue($catalogue->defines($key), sprintf('%s missing in %s', $key, $locale));
                }
            }
        }
    }

    public function testTheValidatorNormalisesParamsAndRefusesUnknownKeys(): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(LeagueRulesValidator::class);

        $rules = $validator->validate(new LeagueRules(count: new LeagueRuleChoice('best_n', ['n' => 4])));
        self::assertSame(['n' => 4, 'dropTiming' => 'at_end', 'minWeeks' => 0, 'substituteNights' => 'counts'], $rules->count->params);
        self::assertSame(['k' => null], $rules->sides->params);

        foreach (
            [
            'count' => new LeagueRules(count: new LeagueRuleChoice('best_n', ['n' => 0])),
            'sides' => new LeagueRules(sides: new LeagueRuleChoice('no_such_side_rule')),
            'tieBreaks' => new LeagueRules(tieBreaks: [new LeagueRuleChoice('no_such_tie_break')]),
            'scoring' => new LeagueRules(scoring: new LeagueRuleChoice('total_time', ['extra' => 1])),
            ] as $family => $wrong
        ) {
            try {
                $validator->validate($wrong);
                self::fail('Refused expected: ' . $family);
            } catch (InvalidLeagueRules $exception) {
                self::assertStringStartsWith($family, $exception->field);
            }
        }
    }

    public function testTheResolverDropsAnUnknownOrInvalidParamButKeepsTheStrategy(): void
    {
        self::bootKernel();
        $resolved = self::getContainer()->get(LeagueRulesResolver::class)->resolve(new LeagueRules(
            count: new LeagueRuleChoice('best_n', ['n' => 4, 'renamedSince' => true, 'minWeeks' => -3]),
        ));

        self::assertSame(BestNCountPolicy::KEY, $resolved->count->rule->key());
        self::assertSame(['n' => 4, 'dropTiming' => 'at_end', 'minWeeks' => 0, 'substituteNights' => 'counts'], $resolved->count->params);
        self::assertSame(['count.minWeeks', 'count.renamedSince'], $resolved->droppedParams);
        self::assertSame([], $resolved->unknownFamilies);
    }

    public function testPointsPerDivisionAreValidatedPerDivisionAndResolvedForEach(): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(LeagueRulesValidator::class);
        $resolver = self::getContainer()->get(LeagueRulesResolver::class);
        $points = new LeagueRules(scoring: new LeagueRuleChoice('points_table', ['table' => [5, 3]]));

        $rules = $validator->validate($points->withDivisionScoring(['gold' => ['table' => [9, 7], 'afterTable' => 'last'], 'silver' => []]), ['gold', 'silver']);
        self::assertSame(['table' => [9, 7], 'participationPoints' => 0, 'afterTable' => 'last'], $rules->divisionScoring['gold']);
        self::assertSame(['table' => PointsTableScoring::DEFAULT_TABLE, 'participationPoints' => 0], $rules->divisionScoring['silver']);

        // A refusal names the division's field; a division of another league is refused
        foreach (
            [
            'divisionScoring.gold.table' => [['gold' => ['table' => [3, 5]]], ['gold']],
            'divisionScoring.gold' => [['gold' => ['nope' => 1]], ['gold']],
            'divisionScoring.bronze' => [['bronze' => []], ['gold']],
            ] as $field => [$divisionScoring, $divisionIds]
        ) {
            try {
                $validator->validate($points->withDivisionScoring($divisionScoring), $divisionIds);
                self::fail('Refused expected: ' . $field);
            } catch (InvalidLeagueRules $exception) {
                self::assertSame($field, $exception->field);
            }
        }

        // A mode without params stores none; another mode clears them
        self::assertSame([], $validator->validate((new LeagueRules())->withDivisionScoring(['gold' => []]))->divisionScoring);
        self::assertSame([], $rules->withChoice(LeagueRules::SCORING, new LeagueRuleChoice('points_field_size'))->divisionScoring);
        self::assertSame($rules->divisionScoring, $rules->withChoice(LeagueRules::SCORING, new LeagueRuleChoice('points_table', ['table' => [1]]))->divisionScoring);

        // Read: each division its own params, a division not named the league's, a division gone dropped (never a 500)
        $stored = $points->withDivisionScoring(['gold' => ['table' => [9, 7], 'afterTable' => 'nope'], 'gone' => ['table' => [1]]]);
        $resolved = $resolver->resolve($stored, ['GOLD', 'silver']);
        self::assertSame([9, 7], $resolved->scoringFor('gold')->params['table']);
        self::assertArrayNotHasKey('afterTable', $resolved->scoringFor('gold')->params, 'an unreadable choice = the default 0, not stored');
        self::assertSame(['points' => [9, 7], 'later' => 0], (new PointsTableScoring())->pointsByPlace($resolved->scoringFor('gold')->params));
        self::assertSame([5, 3], $resolved->scoringFor('silver')->params['table']);
        self::assertSame([5, 3], $resolved->scoringFor(null)->params['table']);
        self::assertSame([5, 3], $resolved->scoringFor('gone')->params['table']);
        self::assertSame(['scoring.afterTable', 'scoring.divisionScoring'], $resolved->droppedParams);
        self::assertTrue($resolved->scoresPerDivision());
        // Without the league's divisions every stored one is read
        self::assertSame([1], $resolver->resolve($stored)->scoringFor('gone')->params['table']);
        // A scoring key no strategy takes: the default mode, no division params
        self::assertFalse($resolver->resolve(new LeagueRules(scoring: new LeagueRuleChoice('gone_mode'), divisionScoring: ['gold' => []]))->scoresPerDivision());
    }

    public function testPointsOfTheWholeRoundGoWithOneListAndAModeThatGivesPointsByPlace(): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(LeagueRulesValidator::class);
        $resolver = self::getContainer()->get(LeagueRulesResolver::class);
        $whole = (new LeagueRules(scoring: new LeagueRuleChoice('points_table', ['table' => [5, 3]])))->withPointsFrom(LeaguePointsFrom::WholeRound);

        self::assertSame(LeaguePointsFrom::WholeRound, $validator->validate($whole)->pointsFrom);
        self::assertTrue($resolver->resolve($whole)->scoresWholeRound());
        self::assertTrue($resolver->resolve($whole)->forOverall()->scoresWholeRound());

        // Lists per division next to it: refused on save, not read when stored
        $both = $whole->withDivisionScoring(['gold' => ['table' => [9, 7]]]);
        $resolved = $resolver->resolve($both, ['gold', 'silver']);
        self::assertTrue($resolved->scoresWholeRound());
        self::assertFalse($resolved->scoresPerDivision());
        self::assertSame(['scoring.divisionScoring'], $resolved->droppedParams);

        try {
            $validator->validate($both, ['gold', 'silver']);
            self::fail('Refused expected');
        } catch (InvalidLeagueRules $exception) {
            self::assertSame(LeagueRules::POINTS_FROM, $exception->field);
        }

        // Another way to score that gives points by place keeps it; one that gives none does not store it
        self::assertSame(LeaguePointsFrom::WholeRound, $validator->validate($whole->withChoice(LeagueRules::SCORING, new LeagueRuleChoice('points_field_size')))->pointsFrom);

        foreach (['total_time', 'percent_of_best'] as $mode) {
            $other = $whole->withChoice(LeagueRules::SCORING, new LeagueRuleChoice($mode));
            self::assertSame(LeaguePointsFrom::Division, $validator->validate($other)->pointsFrom, $mode);
            self::assertFalse($resolver->resolve($other)->scoresWholeRound(), $mode);
        }
    }

    public function testRulesOfANewerVersionAreReadWithAWarningAndNeverStored(): void
    {
        self::bootKernel();
        $rules = LeagueRules::fromArray(['v' => 2, 'count' => ['key' => 'best_n', 'params' => ['n' => 3]]]);
        self::assertSame(2, $rules->version);
        self::assertTrue(self::getContainer()->get(LeagueRulesResolver::class)->resolve($rules)->newerVersion);
        self::assertSame(1, LeagueRules::fromArray([])->version);

        $this->expectException(InvalidLeagueRules::class);
        self::getContainer()->get(LeagueRulesValidator::class)->validate($rules);
    }

    public function testTheResolverReadsAnUnknownRuleAsTheDefault(): void
    {
        self::bootKernel();
        $resolver = self::getContainer()->get(LeagueRulesResolver::class);

        $resolved = $resolver->resolve(new LeagueRules(
            scoring: new LeagueRuleChoice('removed_since'),
            sides: new LeagueRuleChoice('removed_since'),
            tieBreaks: [new LeagueRuleChoice('removed_since')],
        ));

        self::assertSame(TotalTimeScoring::KEY, $resolved->scoring->rule->key());
        self::assertSame(SumTopEqualSides::KEY, $resolved->sides->rule->key());
        self::assertSame([], $resolved->tieBreaks);
        self::assertSame(['tieBreaks', 'scoring', 'sides'], $resolved->unknownFamilies);

        $warnings = LeagueCalculator::compute($resolved, new LeagueInput([], [], [], [], []))->warnings;
        self::assertSame([LeagueWarningKind::UnknownRule], array_values(array_unique(array_map(static fn ($warning): LeagueWarningKind => $warning->kind, $warnings), SORT_REGULAR)));
        self::assertSame([], $resolver->resolve(new LeagueRules())->unknownFamilies);
    }

    public function testBestWeeksAndTheDropTiming(): void
    {
        $policy = new BestNCountPolicy();
        $atEnd = ['n' => 4, 'dropTiming' => 'at_end'];
        $everyWeek = ['n' => 4, 'dropTiming' => 'every_week'];

        // Best 4 of 5: at_end sums everything until all 5 are in
        self::assertSame([0, 1, 2, 3, 4, 4], array_map(static fn (int $counted): int => $policy->required($counted, 5, $atEnd), range(0, 5)));
        // every_week: max(1, counted - 1), never more than counted
        self::assertSame([0, 1, 1, 2, 3, 4], array_map(static fn (int $counted): int => $policy->required($counted, 5, $everyWeek), range(0, 5)));
        // All weeks / more than the weeks = all
        self::assertSame(5, $policy->required(5, 5, ['n' => null, 'dropTiming' => 'at_end']));
        self::assertSame(5, $policy->required(5, 5, ['n' => 9, 'dropTiming' => 'every_week']));
        self::assertSame(2, $policy->minWeeksToRank(['minWeeks' => 2]));
    }

    public function testSidesSumTheirBestTeamsAsManyAsTheSmallerSideHas(): void
    {
        $row = static fn (string $id, null|int $rank, null|int $total): LeagueRow => new LeagueRow($id, $rank, $rank !== null, $total, 4, 4, []);
        $table = new LeagueTable('division', false, 4, 4, [
            $row('n1', 1, 100), $row('s1', 2, 110), $row('n2', 3, 120), $row('n3', 4, 130), $row('s2', 5, 140), $row('n4', 6, 150), $row('s3', null, 90),
        ]);
        $sideOf = ['n1' => 'north', 'n2' => 'north', 'n3' => 'north', 'n4' => 'north', 's1' => 'south', 's2' => 'south', 's3' => 'south'];
        $rule = new SumTopEqualSides();

        $sides = $rule->sides($table, $sideOf, ['north', 'south'], true, ['k' => null]);
        self::assertSame(2, $sides->k);
        self::assertSame(['north', 'south'], array_map(static fn ($side): string => $side->groupId, $sides->rows));
        self::assertSame([220, 250], array_map(static fn ($side): null|int => $side->total, $sides->rows));
        self::assertSame(LeagueValueFormat::Points, $rule->valueFormat(LeagueValueFormat::Points, []));

        // A side with no team in the division takes no part and is not listed; higher wins in points leagues; k caps
        $points = $rule->sides($table, $sideOf, ['north', 'south', 'east'], false, ['k' => 1]);
        self::assertSame(1, $points->k);
        self::assertSame([['south', 1, 110], ['north', 2, 100]], array_map(static fn ($side): array => [$side->groupId, $side->rank, $side->total], $points->rows));

        // A side with teams but none ranked yet: K = 0, no side scores (the other never wins alone)
        $early = $rule->sides($table, ['n1' => 'north', 's3' => 'south'], ['north', 'south'], true, ['k' => null]);
        self::assertNull($early->k);
        self::assertSame([null, null], array_map(static fn ($side): null|int => $side->total, $early->rows));
    }

    public function testEachSidesTopThreeSkipsHiddenTeamsSoTheNextMovesUp(): void
    {
        $row = static fn (string $id, null|int $rank): LeagueRow => new LeagueRow($id, $rank, $rank !== null, 100, 4, 4, []);
        $table = new LeagueTable('division', false, 4, 4, [$row('n1', 1), $row('n2', 2), $row('n3', 3), $row('n4', 4), $row('n5', null)]);
        $sideOf = ['n1' => 'north', 'n2' => 'north', 'n3' => 'north', 'n4' => 'north', 'n5' => 'north'];
        $entrants = ['n2' => new LeagueEntrantInput('n2', 'Two', 'division', 'north', hiddenFromViewer: true)];

        self::assertSame(['north' => ['n1', 'n3', 'n4']], LeagueCalculator::topBySide($table, $sideOf, $entrants));
    }

    public function testTheTablesCarryTheScoringModesFormatAndCountPerDivision(): void
    {
        self::bootKernel();
        $rules = self::getContainer()->get(LeagueRulesResolver::class)->resolve(new LeagueRules());
        $weeks = [new LeagueWeekInput('w1', 1, null, true, false), new LeagueWeekInput('w2', 1, null, true, false)];
        $input = new LeagueInput($weeks, [new LeagueDivisionInput('a', 'A'), new LeagueDivisionInput('b', 'B')], [], [], [], countedByWeekDivision: [
            LeagueInput::weekDivisionKey('w1', 'a') => true,
        ]);

        $result = LeagueCalculator::compute($rules, $input);
        self::assertSame([1, 0], array_map(static fn (LeagueTable $table): int => $table->weeksCounted, $result->tables));
        self::assertSame([LeagueValueFormat::Seconds, LeagueValueFormat::Seconds], array_map(static fn (LeagueTable $table): LeagueValueFormat => $table->format, $result->tables));
        self::assertNull((new TotalTimeScoring())->missedWeekValue(null, [], []));
        self::assertSame(700, (new TotalTimeScoring())->total(new LeagueTotalContext([300, 400], 3, 3, 4, 2), []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function paramVariants(LeagueRule $rule): array
    {
        $variants = [[]];

        foreach ($rule->paramsSchema() as $param) {
            foreach ($param->choices as $choice) {
                $variants[] = [$param->name => $choice];
            }

            if ($param->type === LeagueRuleParam::INT || $param->type === LeagueRuleParam::SECONDS) {
                $variants[] = [$param->name => $param->min];
            }
        }

        // Combinations of two (e.g. n set + a drop timing)
        foreach ($variants as $a) {
            foreach ($variants as $b) {
                if (array_intersect_key($a, $b) === []) {
                    $variants[] = $a + $b;
                }
            }
        }

        return $variants;
    }
}
