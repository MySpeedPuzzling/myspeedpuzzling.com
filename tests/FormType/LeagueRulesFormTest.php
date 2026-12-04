<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use SpeedPuzzling\Web\FormData\LeagueRulesFormData;
use SpeedPuzzling\Web\FormType\LeagueRulesFormType;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueAwards;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueMissedWeekRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueSideRules;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueTieBreaks;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Forms;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Validation;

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
        self::assertContains(MadeUpCountPolicy::KEY, $key->getConfig()->getOption('choices'));

        $params = $form->get('count')->get('params')->get(MadeUpCountPolicy::KEY);
        self::assertInstanceOf(IntegerType::class, $params->get('laps')->getConfig()->getType()->getInnerType());
        self::assertSame('league.rules.count.made_up.params.laps', $params->get('laps')->getConfig()->getOption('label'));
        self::assertInstanceOf(CheckboxType::class, $params->get('loud')->getConfig()->getType()->getInnerType());
        self::assertInstanceOf(ChoiceType::class, $params->get('pace')->getConfig()->getType()->getInnerType());
        self::assertInstanceOf(TextType::class, $params->get('marks')->getConfig()->getType()->getInnerType());
        // Its defaults until chosen
        self::assertSame(3, $params->get('laps')->getData());
    }

    public function testItsSubmittedValuesBecomeTheLeaguesRules(): void
    {
        [$factory, $families] = $this->formWithTheMadeUpPolicy();
        $current = new LeagueRules();
        $form = $factory->create(LeagueRulesFormType::class, LeagueRulesFormData::fromRules($current, $families));

        $submitted = $this->viewData($form->createView());
        $submitted['count']['key'] = MadeUpCountPolicy::KEY;
        $submitted['count']['params'][MadeUpCountPolicy::KEY] = ['laps' => '5', 'loud' => '1', 'pace' => 'brisk', 'marks' => '3, 2, 1'];
        $form->submit($submitted);

        self::assertTrue($form->isSynchronized());
        $data = $form->getData();
        self::assertIsArray($data);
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
            ->addType(new LeagueRulesFormType($families))
            ->getFormFactory();

        return [$factory, $families];
    }

    /**
     * The form's view values as a browser would post them back.
     *
     * @return array<mixed>
     */
    private function viewData(FormView $view): array
    {
        $data = [];

        foreach ($view->children as $name => $child) {
            if ($child->children !== [] && ($child->vars['expanded'] ?? false) === false) {
                $data[$name] = $this->viewData($child);
                continue;
            }

            $value = $child->vars['value'] ?? null;

            if (($child->vars['checked'] ?? null) !== null || in_array('checkbox', $child->vars['block_prefixes'], true)) {
                if (($child->vars['checked'] ?? false) === true) {
                    $data[$name] = '1';
                }
                continue;
            }

            $data[$name] = $value;
        }

        return $data;
    }
}

/**
 * A count policy no form was written for (J20 proof) - one param of every kind the form builds.
 */
final readonly class MadeUpCountPolicy implements LeagueCountPolicy
{
    public const string KEY = 'zz_made_up';

    public function key(): string
    {
        return self::KEY;
    }

    public function translationPrefix(): string
    {
        return 'league.rules.count.made_up';
    }

    public function nameKey(): string
    {
        return $this->translationPrefix() . '.name';
    }

    public function helpKey(): string
    {
        return $this->translationPrefix() . '.help';
    }

    public function paramsSchema(): array
    {
        return [
            LeagueRuleParam::int('laps', 3, 1, 9),
            LeagueRuleParam::bool('loud', false),
            LeagueRuleParam::choice('pace', 'calm', ['calm', 'brisk']),
            LeagueRuleParam::intList('marks', null, 0, 10, 5, nullable: true),
        ];
    }

    public function validate(array $params): array
    {
        return LeagueRuleParam::validateAll($this->paramsSchema(), $params, 'count');
    }

    public function explain(array $params): TranslatableMessage
    {
        return new TranslatableMessage('league.rules.count.made_up.name');
    }

    public function required(int $counted, int $counting, array $params): int
    {
        return $counting;
    }

    public function minWeeksToRank(array $params): int
    {
        return 0;
    }
}
