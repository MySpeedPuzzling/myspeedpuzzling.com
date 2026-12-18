<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRules;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Range;

/**
 * How a league adds up (docs/features/leagues/README.md "Rules", J20) - built entirely from the registered strategies:
 * every family lists every strategy of its registry, each with the fields of its paramsSchema(), labelled through its
 * translation prefix (`.name`, `.help`, `.params.<name>`, `.choices.<name>.<value>`). Nothing here names a strategy:
 * a new strategy class shows up with its fields without a change to this form or its template.
 *
 * Data (LeagueRulesFormData): a single family = `{key, params: {<strategy key>: {<param>: value}}}` - the params of every
 * strategy are fields of their own (two strategies may share a param name), only the chosen one's are read; a list
 * family (tie-breaks, awards) = `{<strategy key>: {on, position, params}}`; then the round score's plain settings.
 *
 * Bounds are checked by the strategies themselves when the handler validates the rules (LeagueRulesValidator) - the
 * controller puts a refusal on the field it names (LeagueRulesFormData::fieldPath()).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class LeagueRulesFormType extends AbstractType
{
    public function __construct(
        private readonly LeagueRuleFamilies $families,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (LeagueRuleFamilies::SINGLE as $family) {
            $strategies = $this->families->strategies($family);
            $familyBuilder = $builder->create($family, FormType::class, ['label' => false]);

            $familyBuilder->add('key', ChoiceType::class, [
                'choices' => array_combine(
                    array_map(static fn (LeagueRule $rule): string => $rule->key(), $strategies),
                    array_map(static fn (LeagueRule $rule): string => $rule->key(), $strategies),
                ),
                'choice_label' => fn (string $key): string => $this->families->registry($family)->get($key)->nameKey(),
                // The template shows each strategy's help under its choice
                'choice_attr' => fn (string $key): array => ['data-rule-help' => $this->families->registry($family)->get($key)->helpKey()],
                'expanded' => true,
                'label' => 'league_manage.rules.family.' . $family,
            ]);

            $paramsBuilder = $familyBuilder->create('params', FormType::class, ['label' => false]);

            foreach ($strategies as $strategy) {
                $paramsBuilder->add(self::strategyParams($builder, $strategy));
            }

            $familyBuilder->add($paramsBuilder);
            // Only the chosen strategy's fields are read: the others' (hidden on the page) are dropped before they are
            // transformed, so a leftover value there never refuses the save
            $familyBuilder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $submitted = $event->getData();

                if (!is_array($submitted)) {
                    return;
                }

                $key = is_string($submitted['key'] ?? null) ? $submitted['key'] : null;
                $params = is_array($submitted['params'] ?? null) ? $submitted['params'] : [];
                $submitted['params'] = $key !== null && array_key_exists($key, $params) ? [$key => $params[$key]] : [];
                $event->setData($submitted);
            });
            $builder->add($familyBuilder);
        }

        foreach (LeagueRuleFamilies::LISTS as $family) {
            $familyBuilder = $builder->create($family, FormType::class, ['label' => false]);

            foreach ($this->families->strategies($family) as $strategy) {
                $strategyBuilder = $familyBuilder->create($strategy->key(), FormType::class, ['label' => false]);
                $strategyBuilder->add('on', CheckboxType::class, [
                    'required' => false,
                    'label' => $strategy->nameKey(),
                    'help' => $strategy->helpKey(),
                ]);

                if ($family === LeagueRules::TIE_BREAKS) {
                    $strategyBuilder->add('position', IntegerType::class, [
                        'required' => false,
                        'label' => 'league_manage.rules.tie_break_position',
                        'attr' => ['min' => 1, 'max' => LeagueRules::TIE_BREAKS_MAX, 'style' => 'max-width: 6rem;'],
                    ]);
                }

                $strategyBuilder->add(self::strategyParams($builder, $strategy, 'params'));
                // A strategy switched off: its (hidden) fields are not read
                $strategyBuilder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                    $submitted = $event->getData();

                    if (is_array($submitted) && ($submitted['on'] ?? '') === '') {
                        $event->setData([]);
                    }
                });
                $familyBuilder->add($strategyBuilder);
            }

            $builder->add($familyBuilder);
        }

        $builder->add('penaltySecondsPerPiece', IntegerType::class, [
            'label' => 'league_manage.rules.penalty_seconds_per_piece',
            'help' => 'league_manage.rules.penalty_seconds_per_piece_help',
            'constraints' => [new Range(min: 0, max: StandingRules::PENALTY_MAX)],
            'attr' => ['min' => 0, 'max' => StandingRules::PENALTY_MAX, 'style' => 'max-width: 8rem;'],
        ]);

        $builder->add('penaliseFinishedMissing', CheckboxType::class, [
            'required' => false,
            'label' => 'league_manage.rules.penalise_finished_missing',
        ]);

        $builder->add('order', EnumType::class, [
            'class' => StandingOrder::class,
            'expanded' => true,
            'label' => 'league_manage.rules.order',
            'choice_label' => static fn (StandingOrder $order): string => 'league_manage.rules.order_choice.' . $order->value,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
        ]);
    }

    /**
     * One strategy's params as a compound field (named after the strategy key, or `$name`), a field per schema param.
     *
     * @param FormBuilderInterface<*> $root
     *
     * @return FormBuilderInterface<mixed>
     */
    public static function strategyParams(FormBuilderInterface $root, LeagueRule $strategy, null|string $name = null, null|string $translationPrefix = null): FormBuilderInterface
    {
        $prefix = $translationPrefix ?? $strategy->translationPrefix();
        $params = $root->create($name ?? $strategy->key(), FormType::class, ['label' => false]);

        foreach ($strategy->paramsSchema() as $param) {
            $label = $prefix . '.params.' . $param->name;

            match ($param->type) {
                LeagueRuleParam::BOOL => $params->add($param->name, CheckboxType::class, [
                    'required' => false,
                    'label' => $label,
                ]),
                LeagueRuleParam::CHOICE => $params->add($param->name, ChoiceType::class, [
                    'choices' => array_combine($param->choices, $param->choices),
                    'choice_label' => static fn (string $value): string => $prefix . '.choices.' . $param->name . '.' . $value,
                    'expanded' => true,
                    'label' => $label,
                ]),
                LeagueRuleParam::INT_LIST => $params->add(
                    $params->create($param->name, TextType::class, [
                        'required' => false,
                        'label' => $label,
                        'help' => 'league_manage.rules.int_list_help',
                        'invalid_message' => 'league_manage.rules.errors.int_list',
                        'invalid_message_parameters' => ['%min%' => $param->min, '%max%' => $param->max, '%items%' => $param->maxItems],
                    ])->addModelTransformer(new CallbackTransformer(
                        static fn (mixed $list): string => is_array($list) ? implode(', ', array_map(static fn (mixed $item): string => is_int($item) ? (string) $item : '', $list)) : '',
                        static function (mixed $text): null|array {
                            $text = trim(is_string($text) ? $text : '');

                            if ($text === '') {
                                return null;
                            }

                            $list = [];

                            foreach (preg_split('/[\s,;]+/', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $item) {
                                if (preg_match('/^-?\d+$/', $item) !== 1) {
                                    throw new TransformationFailedException(sprintf('"%s" is not a whole number.', $item));
                                }

                                $list[] = (int) $item;
                            }

                            return $list;
                        },
                    )),
                ),
                // int, seconds
                default => $params->add($param->name, IntegerType::class, [
                    'required' => false,
                    'label' => $label,
                    'help' => $param->type === LeagueRuleParam::SECONDS ? 'league_manage.rules.seconds_help' : null,
                    // No min/max in the browser: a hidden (not chosen) field would block the save without a word - the
                    // strategy checks the bounds and the refusal lands on the field
                    'attr' => ['style' => 'max-width: 8rem;'],
                ]),
            };
        }

        return $params;
    }
}
