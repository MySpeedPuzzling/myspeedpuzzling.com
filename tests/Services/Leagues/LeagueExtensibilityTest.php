<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Leagues\LeagueCalculator;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * J20: a new strategy is one class. A made-up scoring mode (FastestKeptWeekScoring below) is registered next to the
 * built-in ones and the resolver, the calculator and the reader use it with no other change - none of them reads a key.
 */
final class LeagueExtensibilityTest extends KernelTestCase
{
    use LeagueCalculatorTesting;

    public function testAMadeUpScoringModeIsUsedByTheResolverCalculatorAndReader(): void
    {
        $container = self::getContainer();
        $resolver = new LeagueRulesResolver(
            new LeagueScoringModes([...$container->get(LeagueScoringModes::class)->all(), new FastestKeptWeekScoring()]),
            $container->get(LeagueCountPolicies::class),
            $container->get(LeagueMissedWeekRules::class),
            $container->get(LeagueTieBreaks::class),
            $container->get(LeagueSideRules::class),
            $container->get(LeagueAwards::class),
        );
        $rules = new LeagueRules(scoring: new LeagueRuleChoice(FastestKeptWeekScoring::KEY), count: new LeagueRuleChoice('best_n', ['n' => 2]));

        // Resolver + calculator: aster 3000/2900/3100 keeps 2900 + 3000 → its fastest kept week 2900; birch 2950 + 3300
        $resolved = $resolver->resolve($rules);
        self::assertInstanceOf(FastestKeptWeekScoring::class, $resolved->scoring->rule);
        self::assertSame([], $resolved->unknownFamilies);

        $result = LeagueCalculator::compute($resolved, self::input(self::weeks(3), [self::team('aster'), self::team('birch')], [
            self::done('w1', 'aster', 3000), self::done('w2', 'aster', 2900), self::done('w3', 'aster', 3100),
            self::done('w1', 'birch', 3300), self::done('w2', 'birch', 2950),
        ]));
        self::assertSame(['aster' => [1, 2900], 'birch' => [2, 2950]], self::ranks(self::table($result)));

        // Reader: the stored key reaches the same strategy. Corner Crew keeps 3420, 3450, 3380, 3300 → 3300; Quick
        // Corners keeps 3400, 3380, 3420, 3360 → 3360
        $container->set(LeagueRulesResolver::class, $resolver);
        $container->get(Connection::class)->executeStatement('UPDATE league SET rules = :rules WHERE id = :id', [
            'rules' => json_encode(new LeagueRules(scoring: new LeagueRuleChoice(FastestKeptWeekScoring::KEY), count: new LeagueRuleChoice('best_n', ['n' => 4]))->toArray(), JSON_THROW_ON_ERROR),
            'id' => LeagueFixture::LEAGUE_PAIRS,
        ]);

        $view = $container->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, null);
        $ranks = self::ranks(self::table($view->result, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE));
        self::assertSame([1, 3300], $ranks[LeagueFixture::ENTRANT_CORNER_CREW]);
        self::assertSame([2, 3360], $ranks[LeagueFixture::ENTRANT_QUICK_CORNERS]);
    }
}
