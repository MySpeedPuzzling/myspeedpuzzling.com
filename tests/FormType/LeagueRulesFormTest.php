<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use SpeedPuzzling\Web\FormData\LeagueRulesFormData;
use SpeedPuzzling\Web\FormType\Extension\FieldMarkExtension;
use SpeedPuzzling\Web\FormType\LeagueRulesFormType;
use SpeedPuzzling\Web\FormType\WholeNumberTextType;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Forms;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Validator\Validation;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * J20: the rules form is built from the registries - a strategy class nobody wrote a form field for shows up with its
 * name, help and a field per param, and its submitted values come back as the league's rules. The made-up count policy
 * below is registered next to the real ones; LeagueRulesFormType, LeagueRulesFormData and _rules_form.html.twig stay as
 * they are.
 */
final class LeagueRulesFormTest extends KernelTestCase
{
    public function testAStrategyWithoutAFormChangeIsOfferedWithItsFields(): void
    {
        [$factory, $families] = $this->formWithTheMadeUpPolicy();
        $form = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules(new LeagueRules(), $families));

        $key = $form->get('count')->get('key');
        self::assertInstanceOf(ChoiceType::class, $key->getConfig()->getType()->getInnerType());
        $choices = $key->getConfig()->getOption('choices');
        self::assertIsArray($choices);
        self::assertContains(MadeUpCountPolicy::KEY, $choices);

        $params = $form->get('count')->get('params')->get(MadeUpCountPolicy::KEY);
        self::assertInstanceOf(WholeNumberTextType::class, $params->get('laps')->getConfig()->getType()->getInnerType());
        self::assertSame('league.rules.count.made_up.params.laps', $params->get('laps')->getConfig()->getOption('label'));
        self::assertInstanceOf(CheckboxType::class, $params->get('loud')->getConfig()->getType()->getInnerType());
        self::assertInstanceOf(ChoiceType::class, $params->get('pace')->getConfig()->getType()->getInnerType());
        self::assertInstanceOf(TextType::class, $params->get('marks')->getConfig()->getType()->getInnerType());
        // Its defaults until chosen
        self::assertSame(3, $params->get('laps')->getData());
    }

    public function testThePageTemplateRendersItWithoutAChange(): void
    {
        [$factory, $families] = $this->formWithTheMadeUpPolicy();
        $form = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules(new LeagueRules(), $families));

        $html = self::getContainer()->get(Environment::class)->render('league_manage/_rules_form.html.twig', ['rules' => $form->createView(), 'season_word' => LeagueSeasonWord::Week]);
        $page = new Crawler($html);

        self::assertCount(1, $page->filter(sprintf('[data-rule-family="count"] input[type="radio"][name$="[count][key]"][value="%s"]', MadeUpCountPolicy::KEY)));
        foreach (['laps', 'loud', 'pace', 'marks'] as $param) {
            self::assertGreaterThan(0, $page->filter(sprintf('[data-rule-params="%s"] [name*="[count][params][%s][%s]"]', MadeUpCountPolicy::KEY, MadeUpCountPolicy::KEY, $param))->count(), $param);
        }
    }

    public function testItsSubmittedValuesBecomeTheLeaguesRules(): void
    {
        [$factory, $families] = $this->formWithTheMadeUpPolicy();
        $current = new LeagueRules();
        $form = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families));

        $submitted = $this->viewData($form->createView());
        $count = $submitted['count'] ?? null;
        self::assertIsArray($count);
        $params = $count['params'] ?? null;
        self::assertIsArray($params);
        $params[MadeUpCountPolicy::KEY] = ['laps' => '5', 'loud' => '1', 'pace' => 'brisk', 'marks' => '3, 2, 1'];
        $submitted['count'] = ['key' => MadeUpCountPolicy::KEY, 'params' => $params];
        $form->submit($submitted);

        self::assertTrue($form->isSynchronized());
        $data = $form->getData();
        $rules = LeagueRulesFormData::toRules($data, $current, $families);

        self::assertSame(MadeUpCountPolicy::KEY, $rules->count->key);
        self::assertSame(['laps' => 5, 'loud' => true, 'pace' => 'brisk', 'marks' => [3, 2, 1]], $rules->count->params);
        // The other families are kept
        self::assertSame($current->scoring->key, $rules->scoring->key);

        // ... and the stored rules open the form on it again
        $again = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($rules, $families));
        self::assertSame(MadeUpCountPolicy::KEY, $again->get('count')->get('key')->getData());
        self::assertSame(5, $again->get('count')->get('params')->get(MadeUpCountPolicy::KEY)->get('laps')->getData());
    }

    public function testARefusedParamIsPutOnItsField(): void
    {
        [, $families] = $this->formWithTheMadeUpPolicy();
        $data = ['count' => ['key' => MadeUpCountPolicy::KEY]];

        self::assertSame(['count', 'params', MadeUpCountPolicy::KEY, 'laps'], LeagueRulesFormData::fieldPath('count.laps', $data, $families));
        self::assertSame(9, LeagueRulesFormData::param('count.laps', $data, $families)?->max);
        self::assertNull(LeagueRulesFormData::fieldPath('v', $data, $families));
    }

    /**
     * Points per division (moving-divisions.md Part 2): from 2 divisions the scoring family asks "Same points for every
     * division / Each division has its own" and has every strategy's params again per division - a division without
     * its own starts at the league's; the points list gets the editor's markup; "same" stores none.
     */
    public function testPointsPerDivision(): void
    {
        [$factory, $families] = $this->formWithTheMadeUpPolicy();
        $divisions = ['gold-id' => 'Gold', 'silver-id' => 'Silver'];
        $current = new LeagueRules(scoring: new LeagueRuleChoice('points_table', ['table' => [5, 3], 'participationPoints' => 0, 'afterTable' => 'zero']))
            ->withDivisionScoring(['gold-id' => ['table' => [9, 7], 'participationPoints' => 0, 'afterTable' => 'last']]);
        $form = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families, array_keys($divisions)), ['divisions' => $divisions]);

        self::assertSame(LeagueRulesFormType::OWN_PER_DIVISION, $form->get('scoring')->get('perDivision')->getData());
        $byDivision = $form->get('scoring')->get('divisions');
        self::assertSame([9, 7], $byDivision->get('gold-id')->get('points_table')->get('table')->getData());
        self::assertSame('last', $byDivision->get('gold-id')->get('points_table')->get('afterTable')->getData());
        self::assertSame([5, 3], $byDivision->get('silver-id')->get('points_table')->get('table')->getData(), 'the league\'s until set');
        self::assertFalse($byDivision->get('gold-id')->has('total_time'), 'a mode without params has nothing per division');

        // The page: the switch, the league's and every division's fields, the editor on the points list
        $html = self::getContainer()->get(Environment::class)->render('league_manage/_rules_form.html.twig', [
            'season_word' => LeagueSeasonWord::Week,
            'rules' => $form->createView(),
            'points_lists' => ['points_table' => ['list' => 'table', 'later' => 'afterTable']],
        ]);
        $page = new Crawler($html);
        self::assertCount(3, $page->filter('[data-division-scoring-switch] input[type="radio"][name$="[scoring][perDivision]"]'));
        self::assertCount(1, $page->filter('[data-rule-family="scoring"][data-controller="league-points"]'));
        // The ways to score follow as a second list: it says its question, too
        self::assertCount(1, $page->filter('[data-division-scoring-switch] + [data-division-scoring-next] + .mng-options'));
        $block = $page->filter('[data-rule-params="points_table"][data-league-points-target="block"][data-points-list="table"][data-points-later="afterTable"]');
        self::assertCount(1, $block);
        self::assertCount(1, $block->filter('[data-division-scoring="same"] [data-rule-param="table"][data-points-scope="same"] input[type="text"]'));
        self::assertSame('9, 7', $block->filter('[data-points-division="gold-id"][data-points-label="Gold"] [data-rule-param="table"][data-points-scope="gold-id"] input')->attr('value'));
        self::assertSame('5, 3', $block->filter('[data-points-division="silver-id"] [data-rule-param="table"] input')->attr('value'));
        self::assertCount(0, $page->filter('[data-rule-params="total_time"]'));
        self::assertCount(1, $page->filter('[data-rule-choice="total_time"][data-rule-no-params]'));

        // Submitted: each division's own table, as typed or pasted (tabs, spaces, commas)
        $submitted = $this->viewData($form->createView());
        $scoring = $submitted['scoring'] ?? null;
        self::assertIsArray($scoring);
        $scoring['perDivision'] = LeagueRulesFormType::OWN_PER_DIVISION;
        $gold = ['points_table' => ['table' => "50\t47\t45", 'participationPoints' => '0', 'afterTable' => 'last']];
        $scoring['divisions'] = ['gold-id' => $gold, 'silver-id' => ['points_table' => ['table' => '29, 27 25', 'participationPoints' => '0', 'afterTable' => 'zero']]];
        $form->submit(['scoring' => $scoring] + $submitted);
        self::assertTrue($form->isSynchronized());
        $rules = LeagueRulesFormData::toRules($form->getData(), $current, $families);
        self::assertSame([
            'gold-id' => ['table' => [50, 47, 45], 'participationPoints' => 0, 'afterTable' => 'last'],
            'silver-id' => ['table' => [29, 27, 25], 'participationPoints' => 0, 'afterTable' => 'zero'],
        ], $rules->divisionScoring);

        // A place left empty in the middle (the points editor keeps it) is refused on its field, naming the place - the
        // later places never move up; empty places at the end are nothing
        $gap = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families, array_keys($divisions)), ['divisions' => $divisions]);
        $scoring['divisions']['silver-id']['points_table']['table'] = '29, , 25';
        $scoring['divisions']['gold-id']['points_table']['table'] = '50, 47, 45, , ';
        $gap->submit(['scoring' => $scoring] + $submitted);
        $silverTable = $gap->get('scoring')->get('divisions')->get('silver-id')->get('points_table')->get('table');
        self::assertFalse($silverTable->isSynchronized());
        $error = $silverTable->getErrors()->current();
        self::assertSame('league_manage.rules.errors.int_list_gap', $error->getMessageTemplate());
        self::assertSame(2, $error->getMessageParameters()['%place%'] ?? null);
        self::assertTrue($gap->get('scoring')->get('divisions')->get('gold-id')->get('points_table')->get('table')->isSynchronized());
        self::assertSame([50, 47, 45], $gap->get('scoring')->get('divisions')->get('gold-id')->get('points_table')->get('table')->getData());
        $scoring['divisions']['silver-id']['points_table']['table'] = '29, 27 25';
        $scoring['divisions']['gold-id'] = $gold;

        // "Same points for every division": none stored, whatever the division fields hold
        $same = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families, array_keys($divisions)), ['divisions' => $divisions]);
        $scoring['perDivision'] = LeagueRulesFormType::SAME_FOR_EVERY_DIVISION;
        $gold['points_table']['table'] = 'not a number';
        $scoring['divisions']['gold-id'] = $gold;
        $same->submit(['scoring' => $scoring] + $submitted);
        self::assertTrue($same->isSynchronized(), 'the fields of "own" are not read');
        self::assertSame([], LeagueRulesFormData::toRules($same->getData(), $current, $families)->divisionScoring);

        // Fewer than 2 divisions: no such fields, the stored ones kept
        $one = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families, ['gold-id']), ['divisions' => ['gold-id' => 'Gold']]);
        self::assertFalse($one->get('scoring')->has('perDivision'));
        $one->submit($this->viewData($one->createView()));
        self::assertSame($current->divisionScoring, LeagueRulesFormData::toRules($one->getData(), $current, $families)->divisionScoring);

        // A refusal of a division's table lands on that division's field
        $data = ['scoring' => ['key' => 'points_table']];
        self::assertSame(['scoring', 'divisions', 'gold-id', 'points_table', 'table'], LeagueRulesFormData::fieldPath('divisionScoring.gold-id.table', $data, $families));
        self::assertSame(LeagueRuleParam::INT_LIST, LeagueRulesFormData::param('divisionScoring.gold-id.table', $data, $families)?->type);
        self::assertSame(['scoring', 'perDivision'], LeagueRulesFormData::fieldPath('divisionScoring.bronze-id', $data, $families));
    }

    /**
     * @return array{FormFactoryInterface, LeagueRuleFamilies}
     */
    private function formWithTheMadeUpPolicy(): array
    {
        $real = self::getContainer()->get(LeagueRuleFamilies::class);
        $scoring = $real->registry(LeagueRules::SCORING);
        $missed = $real->registry(LeagueRules::MISSED_WEEK);
        $tieBreaks = $real->registry(LeagueRules::TIE_BREAKS);
        $sides = $real->registry(LeagueRules::SIDES);
        $awards = $real->registry(LeagueRules::AWARDS);
        self::assertInstanceOf(LeagueScoringModes::class, $scoring);
        self::assertInstanceOf(LeagueMissedWeekRules::class, $missed);
        self::assertInstanceOf(LeagueTieBreaks::class, $tieBreaks);
        self::assertInstanceOf(LeagueSideRules::class, $sides);
        self::assertInstanceOf(LeagueAwards::class, $awards);

        /** @var list<LeagueCountPolicy> $count */
        $count = [...$real->strategies(LeagueRules::COUNT), new MadeUpCountPolicy()];
        $families = new LeagueRuleFamilies($scoring, new LeagueCountPolicies($count), $missed, $tieBreaks, $sides, $awards);

        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addTypeExtension(new FieldMarkExtension())
            ->addType(new LeagueRulesFormType($families, new LeagueWords(new IdentityTranslator())))
            ->getFormFactory();

        return [$factory, $families];
    }

    /**
     * The form's view values as a browser would post them back.
     *
     * @return array<string, mixed>
     */
    private function viewData(FormView $view): array
    {
        $data = [];

        foreach ($view->children as $name => $child) {
            if ($child->children !== [] && ($child->vars['expanded'] ?? false) === false) {
                $data[(string) $name] = $this->viewData($child);
                continue;
            }

            $value = $child->vars['value'] ?? null;

            if (($child->vars['checked'] ?? null) !== null || in_array('checkbox', (array) ($child->vars['block_prefixes'] ?? []), true)) {
                if (($child->vars['checked'] ?? false) === true) {
                    $data[(string) $name] = '1';
                }
                continue;
            }

            $data[(string) $name] = $value;
        }

        return $data;
    }
}
