<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every way of scoring and every period a ranking offers speaks a ranking's words (events and people, never weeks and
 * teams) in all six languages, its sentences included (docs/features/leagues/ranking.md "How it works").
 */
final class RankingRulesInWordsTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    public function testEveryOfferedStrategyHasItsRankingWordsInEveryLanguage(): void
    {
        $container = self::getContainer();
        $ruleBook = $container->get(RankingRuleBook::class);
        $words = $container->get(RankingRulesInWords::class);
        $translator = $container->get('translator');
        self::assertInstanceOf(\Symfony\Component\Translation\TranslatorBagInterface::class, $translator);
        $missing = [];

        $check = static function (string $key, string $what) use ($translator, &$missing): void {
            foreach (self::LOCALES as $locale) {
                if ($translator->getCatalogue($locale)->defines($key) === false) {
                    $missing[] = "$locale $key ($what)";
                }
            }
        };
        $sentences = static function (RankingRules $rules) use ($words, $check): void {
            foreach ([...$words->of($rules), ...$words->short($rules)] as $sentence) {
                $check($sentence->getMessage(), 'a sentence');
            }
        };
        $params = static function (LeagueRule $rule) use ($check): void {
            $prefix = RankingRulesInWords::rankingKey($rule->translationPrefix());
            $check(RankingRulesInWords::nameKey($rule), $rule->key());
            $check(RankingRulesInWords::helpKey($rule), $rule->key());

            foreach ($rule->paramsSchema() as $param) {
                $check($prefix . '.params.' . $param->name, $rule->key());

                foreach ($param->choices as $choice) {
                    $check($prefix . '.choices.' . $param->name . '.' . $choice, $rule->key());
                }
            }
        };

        foreach ($ruleBook->scorings() as $key => $scoring) {
            $params($scoring);
            $sentences(new RankingRules(scoring: new LeagueRuleChoice($key)));
        }

        foreach ($ruleBook->periods() as $key => $period) {
            $params($period);
            $sentences(new RankingRules(period: new LeagueRuleChoice($key)));
        }

        foreach ([null, 3] as $best) {
            foreach ([0, 5] as $needed) {
                foreach (RankingTogether::cases() as $together) {
                    $sentences(new RankingRules(count: new LeagueRuleChoice('best_n', ['n' => $best, 'minWeeks' => $needed, 'dropTiming' => 'every_week']), together: $together));
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)));
    }

    public function testTheSentencesSayWhatTheCalculatorDoes(): void
    {
        $words = self::getContainer()->get(RankingRulesInWords::class);
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $text = static fn (RankingRules $rules): string => implode(' ', array_map(static fn (TranslatableMessage $sentence): string => $sentence->trans($translator, 'en'), $words->of($rules)));

        $rules = RankingData::rules(months: 24, best: 5, needed: 5);
        self::assertStringContainsString('Events of the last 2 years count.', $text($rules));
        self::assertStringContainsString('Your best 5 events are added up.', $text($rules));
        self::assertStringContainsString('You get a place after 5 events.', $text($rules));
        self::assertStringContainsString('Events of the last 18 months count.', $text(RankingData::rules(months: 18)));
        self::assertStringNotContainsString('week', strtolower($text($rules)));
        self::assertStringNotContainsString('team', strtolower($text($rules)));
    }
}
