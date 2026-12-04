<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\UnknownLeagueRule;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\SumTopEqualSides;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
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
        ];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);

            foreach ($rules as $rule) {
                $explain = $rule->explain($rule->validate([]));

                foreach ([$rule->nameKey(), $rule->helpKey(), $explain->getMessage()] as $key) {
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
        self::assertSame(['n' => 4, 'dropTiming' => 'at_end', 'minWeeks' => 0], $rules->count->params);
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

    public function testTheResolverReadsAnUnknownRuleAsTheDefault(): void
    {
        self::bootKernel();
        $resolver = self::getContainer()->get(LeagueRulesResolver::class);

        $resolved = $resolver->resolve(new LeagueRules(
            count: new LeagueRuleChoice('best_n', ['n' => 'four']),
            sides: new LeagueRuleChoice('removed_since'),
            tieBreaks: [new LeagueRuleChoice('removed_since')],
        ));

        self::assertSame(BestNCountPolicy::KEY, $resolved->count->rule->key());
        self::assertSame(['n' => null, 'dropTiming' => 'at_end', 'minWeeks' => 0], $resolved->count->params);
        self::assertSame(SumTopEqualSides::KEY, $resolved->sides->rule->key());
        self::assertSame([], $resolved->tieBreaks);
        self::assertSame(['tieBreaks', 'count', 'sides'], $resolved->unknownFamilies);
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
        self::assertSame(['north' => ['n1', 'n2', 'n3'], 'south' => ['s1', 's2']], $sides->topBySide);

        // A side without ranked teams has no score; higher wins in points leagues; k caps
        $points = $rule->sides($table, $sideOf, ['north', 'south', 'east'], false, ['k' => 1]);
        self::assertSame(1, $points->k);
        self::assertSame([['south', 1, 110], ['north', 2, 100], ['east', null, null]], array_map(static fn ($side): array => [$side->groupId, $side->rank, $side->total], $points->rows));
    }
}
