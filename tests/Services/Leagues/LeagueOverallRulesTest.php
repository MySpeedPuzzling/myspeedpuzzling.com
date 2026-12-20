<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Services\Leagues\Rules\Overall\AllResultsOverall;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The rule family `overall` (docs/features/leagues/moving-divisions.md Part 3) and the text param it brought: stored only
 * when not `none`, validated (a name of at most 40 characters, trimmed), read leniently, its own best N swapped into
 * the league's count rule (drop timing and minimum weeks kept), said in words.
 */
final class LeagueOverallRulesTest extends KernelTestCase
{
    public function testTheTextParamIsTrimmedAndLimited(): void
    {
        $name = LeagueRuleParam::text('name', '', 5);

        self::assertSame('Ab c', $name->check("  Ab \n c ", 'overall'));
        self::assertSame('', $name->check('', 'overall'));
        self::assertSame('Žluť', $name->check('Žluť', 'overall'), 'characters, not bytes');

        foreach ([123456, 'Longer', null] as $wrong) {
            try {
                $name->check($wrong, 'overall');
                self::fail('Refused expected');
            } catch (InvalidLeagueRules $refused) {
                self::assertSame('overall.name', $refused->field);
            }
        }

        // Read leniently: a wrong value is the default, named
        self::assertSame(['params' => ['name' => ''], 'dropped' => ['name']], LeagueRuleParam::readAll([$name], ['name' => 'Far too long']));
    }

    public function testNoneIsNotStoredAndAllResultsIsValidatedAndResolved(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $validator = $container->get(LeagueRulesValidator::class);
        $resolver = $container->get(LeagueRulesResolver::class);

        // A league that sets nothing stores exactly what it did
        self::assertArrayNotHasKey('overall', $validator->validate(new LeagueRules())->toArray());
        self::assertArrayNotHasKey('overall', LeagueRules::fromArray(['overall' => ['key' => 'none', 'params' => []]])->toArray());

        $rules = $validator->validate(new LeagueRules(
            count: new LeagueRuleChoice('best_n', ['n' => 12, 'dropTiming' => 'every_week', 'minWeeks' => 3]),
            overall: new LeagueRuleChoice(AllResultsOverall::KEY, ['name' => '  Club ranking ', 'n' => 10]),
        ));
        self::assertSame(['key' => 'all_results', 'params' => ['name' => 'Club ranking', 'n' => 10, 'position' => 'first', 'marks' => true]], $rules->toArray()['overall'] ?? null);
        self::assertEquals($rules, LeagueRules::fromArray($rules->toArray()));

        $resolved = $resolver->resolve($rules);
        self::assertTrue($resolved->hasOverall());
        self::assertSame(['n' => 10, 'dropTiming' => 'every_week', 'minWeeks' => 3, 'substituteNights' => 'counts'], $resolved->countOfOverall()->params);
        self::assertSame(12, $resolved->count->params['n'], 'the division tables keep the league\'s');
        self::assertSame(10, $resolved->forOverall()->count->params['n']);

        // Empty n = the league's count rule
        $leagues = $resolver->resolve($rules->withChoice(LeagueRules::OVERALL, new LeagueRuleChoice(AllResultsOverall::KEY)));
        self::assertSame($leagues->count, $leagues->countOfOverall());

        // Its own minimum, alone or with n: the league's count rule with that number; empty is not stored
        $minimum = $validator->validate($rules->withChoice(LeagueRules::OVERALL, new LeagueRuleChoice(AllResultsOverall::KEY, ['minWeeks' => 6])));
        self::assertSame(6, $minimum->toArray()['overall']['params']['minWeeks'] ?? null);
        self::assertSame(['n' => 12, 'dropTiming' => 'every_week', 'minWeeks' => 6, 'substituteNights' => 'counts'], $resolver->resolve($minimum)->countOfOverall()->params);
        self::assertSame(3, $resolver->resolve($minimum)->count->params['minWeeks']);
        self::assertSame($rules->toArray(), $validator->validate($rules->withChoice(LeagueRules::OVERALL, new LeagueRuleChoice(AllResultsOverall::KEY, ['name' => 'Club ranking', 'n' => 10, 'minWeeks' => null])))->toArray());

        // Refused on write, named by its field
        foreach (['name' => str_repeat('x', 41), 'position' => 'middle', 'n' => 0, 'minWeeks' => 0] as $param => $value) {
            try {
                $validator->validate(new LeagueRules(overall: new LeagueRuleChoice(AllResultsOverall::KEY, [$param => $value])));
                self::fail('Refused expected: ' . $param);
            } catch (InvalidLeagueRules $refused) {
                self::assertSame('overall.' . $param, $refused->field);
            }
        }

        // Read leniently: an unknown key = none + a warning, a bad param = its default + a warning
        $unknown = $resolver->resolve(LeagueRules::fromArray(['overall' => ['key' => 'gone', 'params' => []]]));
        self::assertFalse($unknown->hasOverall());
        self::assertContains('overall', $unknown->unknownFamilies);
        $dropped = $resolver->resolve(LeagueRules::fromArray(['overall' => ['key' => 'all_results', 'params' => ['name' => str_repeat('x', 41)]]]));
        self::assertTrue($dropped->hasOverall());
        self::assertContains('overall.name', $dropped->droppedParams);
    }

    public function testTheRulesInWordsNameTheOverallTable(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $words = $container->get(LeagueRulesInWords::class);
        $translator = $container->get(TranslatorInterface::class);
        $rules = new LeagueRules(overall: new LeagueRuleChoice(AllResultsOverall::KEY, ['name' => 'Club ranking', 'n' => 10]));
        $twoDivisions = ['a' => 'Gold', 'b' => 'Silver'];

        $lines = array_map(static fn ($line): string => $line->trans($translator, 'en'), $words->together($rules, 12, \SpeedPuzzling\Web\Value\RoundCategory::Solo, divisionNames: $twoDivisions));
        self::assertContains('Club ranking: one more table with every result from every division - the best 10 weeks count', $lines);

        $half = $rules->withChoice(LeagueRules::OVERALL, new LeagueRuleChoice(AllResultsOverall::KEY, ['name' => 'Club ranking', 'n' => 10, 'minWeeks' => 6]));
        $lines = array_map(static fn ($line): string => $line->trans($translator, 'en'), $words->together($half, 12, \SpeedPuzzling\Web\Value\RoundCategory::Solo, divisionNames: $twoDivisions));
        self::assertContains('Club ranking: one more table with every result from every division - the best 10 weeks count. For a place in it: at least 6 weeks played', $lines);

        $unnamed = new LeagueRules(overall: new LeagueRuleChoice(AllResultsOverall::KEY));
        $lines = array_map(static fn ($line): string => $line->trans($translator, 'cs'), $words->together($unnamed, 12, \SpeedPuzzling\Web\Value\RoundCategory::Solo, divisionNames: $twoDivisions));
        self::assertContains('Celkově: ještě jedna tabulka se všemi výsledky ze všech divizí', $lines);

        // One division: no table is made, so nothing is said
        $lines = array_map(static fn ($line): string => $line->trans($translator, 'en'), $words->together($rules, 12, \SpeedPuzzling\Web\Value\RoundCategory::Solo, divisionNames: ['a' => 'Gold']));
        self::assertSame([], array_filter($lines, static fn (string $line): bool => str_contains($line, 'Club ranking')));
        self::assertSame(['league.rules.overall.all_results.name'], array_map(static fn ($line): string => $line->getMessage(), $words->choices($rules, 12)['overall']));
    }
}
