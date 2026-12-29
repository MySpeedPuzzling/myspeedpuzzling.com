<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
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
use Symfony\Component\Form\FormInterface;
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
 * Points per division (moving-divisions.md Part 2, option `divisions` = id => name, from 2 divisions): the scoring family
 * gets `perDivision` (`same` | `own` | `whole` - Part 7) and `divisions` = `{<division id>: {<strategy key>: {<param>: value}}}` - every
 * strategy with params again per division, only the chosen one's read and only when `own`.
 *
 * The overall table (moving-divisions.md Part 3, `LeagueRuleFamilies::FROM_TWO_DIVISIONS`) is a family of the form only
 * from 2 divisions. A param with a help text (LeagueRuleParam::$withHelp, every text param) shows `<prefix>.params_help.<name>`.
 *
 * `seasonWord` (moving-divisions.md Part 4): what the league calls a date of its season, Week / Round. Every label says
 * the league's word (option `season_word`, LeagueWords) - the twin of a key that says week.
 *
 * Bounds are checked by the strategies themselves when the handler validates the rules (LeagueRulesValidator) - the
 * controller puts a refusal on the field it names (LeagueRulesFormData::fieldPath()).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class LeagueRulesFormType extends AbstractType
{
    public const string SAME_FOR_EVERY_DIVISION = 'same';
    public const string OWN_PER_DIVISION = 'own';
    // One list for everybody, by the place in the whole round (LeaguePointsFrom::WholeRound)
    public const string WHOLE_ROUND = 'whole';

    public function __construct(
        private readonly LeagueRuleFamilies $families,
        private readonly LeagueWords $leagueWords,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $divisions */
        $divisions = $options['divisions'];
        $perDivision = count($divisions) >= 2;
        /** @var int $sides */
        $sides = $options['sides'];
        /** @var LeagueSeasonWord $word */
        $word = $options['season_word'];
        $key = fn (string $id): string => $this->leagueWords->id($id, $word);

        $builder->add(LeagueRules::SEASON_WORD, EnumType::class, [
            'class' => LeagueSeasonWord::class,
            'expanded' => true,
            'label' => 'league_manage.rules.season_word.label',
            'choice_label' => static fn (LeagueSeasonWord $choice): string => 'league_manage.rules.season_word.' . $choice->value,
        ]);

        if ($sides >= 2) {
            $builder->add(LeagueRules::SIDE_TABLES, EnumType::class, [
                'class' => LeagueSideTables::class,
                'expanded' => true,
                'label' => 'league_manage.rules.side_tables.label',
                'choice_label' => static fn (LeagueSideTables $choice): string => 'league_manage.rules.side_tables.' . $choice->value,
            ]);
        }

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            // The overall table needs 2 divisions (moving-divisions.md Part 3) - without the field the stored choice stays
            if (LeagueRuleFamilies::isOffered($family, count($divisions), $sides) === false) {
                continue;
            }

            $strategies = $this->families->strategies($family);
            $familyBuilder = $builder->create($family, FormType::class, ['label' => false]);

            $familyBuilder->add('key', ChoiceType::class, [
                'choices' => array_combine(
                    array_map(static fn (LeagueRule $rule): string => $rule->key(), $strategies),
                    array_map(static fn (LeagueRule $rule): string => $rule->key(), $strategies),
                ),
                'choice_label' => fn (string $strategy): string => $key($this->families->registry($family)->get($strategy)->nameKey()),
                // The template shows each strategy's help under its choice
                'choice_attr' => fn (string $strategy): array => ['data-rule-help' => $key($this->families->registry($family)->get($strategy)->helpKey())],
                'expanded' => true,
                'label' => $key('league_manage.rules.family.' . $family),
            ]);

            $paramsBuilder = $familyBuilder->create('params', FormType::class, ['label' => false]);

            foreach ($strategies as $strategy) {
                $paramsBuilder->add(self::strategyParams($builder, $strategy, key: $key));
            }

            $familyBuilder->add($paramsBuilder);

            if ($family === LeagueRules::SCORING && $perDivision) {
                $familyBuilder->add('perDivision', ChoiceType::class, [
                    'choices' => [self::SAME_FOR_EVERY_DIVISION => self::SAME_FOR_EVERY_DIVISION, self::OWN_PER_DIVISION => self::OWN_PER_DIVISION, self::WHOLE_ROUND => self::WHOLE_ROUND],
                    'choice_label' => static fn (string $value): string => 'league_manage.rules.division_scoring.' . $value,
                    'expanded' => true,
                    'label' => 'league_manage.rules.division_scoring.label',
                ]);
                $divisionsBuilder = $familyBuilder->create('divisions', FormType::class, ['label' => false]);

                foreach ($divisions as $divisionId => $name) {
                    $divisionBuilder = $divisionsBuilder->create((string) $divisionId, FormType::class, ['label' => $name, 'translation_domain' => false]);

                    foreach ($strategies as $strategy) {
                        if ($strategy->paramsSchema() !== []) {
                            // The division's name is its label as typed (no translation); its params' labels are ours
                            $divisionBuilder->add(self::strategyParams($builder, $strategy, key: $key, translationDomain: 'messages'));
                        }
                    }

                    $divisionsBuilder->add($divisionBuilder);
                }

                $familyBuilder->add($divisionsBuilder);
            }

            // Only the chosen strategy's fields are read: what the others' (hidden on the page) hold never refuses the
            // save (withHarmlessLeftovers()) - per division only while "own" is chosen
            $familyBuilder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($strategies): void {
                $submitted = $event->getData();

                if (!is_array($submitted)) {
                    return;
                }

                $key = is_string($submitted['key'] ?? null) ? $submitted['key'] : null;
                $params = is_array($submitted['params'] ?? null) ? $submitted['params'] : [];
                $form = $event->getForm();
                // While each division has its own the league's are hidden, too
                $own = $form->has('perDivision') && ($submitted['perDivision'] ?? null) === self::OWN_PER_DIVISION;
                $submitted['params'] = self::withHarmlessLeftovers($form->get('params'), $params, $strategies, $own ? null : $key);

                if ($form->has('divisions') && array_key_exists('divisions', $submitted)) {
                    $divisions = is_array($submitted['divisions']) ? $submitted['divisions'] : [];

                    foreach ($divisions as $divisionId => $divisionParams) {
                        if ($form->get('divisions')->has((string) $divisionId)) {
                            $divisions[$divisionId] = self::withHarmlessLeftovers($form->get('divisions')->get((string) $divisionId), is_array($divisionParams) ? $divisionParams : [], $strategies, $own ? $key : null);
                        }
                    }

                    $submitted['divisions'] = $divisions;
                }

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
                    'label' => $key($strategy->nameKey()),
                    'help' => $key($strategy->helpKey()),
                ]);

                if ($family === LeagueRules::TIE_BREAKS) {
                    // Only an order: any whole number will do
                    $strategyBuilder->add('position', WholeNumberTextType::class, [
                        'required' => false,
                        'label' => 'league_manage.rules.tie_break_position',
                        'attr' => ['style' => 'max-width: 6rem;'],
                    ]);
                }

                $strategyBuilder->add(self::strategyParams($builder, $strategy, 'params', key: $key));
                // A strategy switched off: its (hidden) fields are not read
                $strategyBuilder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($strategy): void {
                    $submitted = $event->getData();

                    if (is_array($submitted) && ($submitted['on'] ?? '') === '') {
                        $params = is_array($submitted['params'] ?? null) ? $submitted['params'] : [];
                        $event->setData(['params' => self::harmlessLeftovers($event->getForm()->get('params'), $params, $strategy)]);
                    }
                });
                $familyBuilder->add($strategyBuilder);
            }

            $builder->add($familyBuilder);
        }

        $builder->add('penaltySecondsPerPiece', IntegerType::class, [
            'field_mark' => FieldMark::None, // it always has an answer
            'label' => 'league_manage.rules.penalty_seconds_per_piece',
            'help' => $key('league_manage.rules.penalty_seconds_per_piece_help'),
            'constraints' => [new Range(min: 0, max: StandingRules::PENALTY_MAX)],
            'attr' => ['min' => 0, 'max' => StandingRules::PENALTY_MAX, 'style' => 'max-width: 8rem;'],
        ]);

        $builder->add('penaliseFinishedMissing', CheckboxType::class, [
            'required' => false,
            'label' => 'league_manage.rules.penalise_finished_missing',
        ]);

        $builder->add('order', EnumType::class, [
            'field_mark' => FieldMark::None, // it always has an answer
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
            // id => name, in their order - from 2 the scoring may differ per division
            'divisions' => [],
            // What the league calls a date of its season (moving-divisions.md Part 4)
            'season_word' => LeagueSeasonWord::Week,
            // How many sides it has - from 2 they may be ranked each on its own (side-tables.md)
            'sides' => 0,
        ]);
        $resolver->setAllowedTypes('sides', 'int');
        $resolver->setAllowedTypes('divisions', 'array');
        $resolver->setAllowedTypes('season_word', LeagueSeasonWord::class);
    }

    /**
     * The submitted params of a family's strategies with those of the strategies not chosen made harmless
     * (harmlessLeftovers()); the chosen one's stay as they were sent.
     *
     * @param FormInterface<mixed> $fields a child per strategy (strategyParams())
     * @param array<mixed> $submitted strategy key => its params
     * @param array<LeagueRule> $strategies
     *
     * @return array<mixed>
     */
    public static function withHarmlessLeftovers(FormInterface $fields, array $submitted, array $strategies, null|string $chosen): array
    {
        foreach ($strategies as $strategy) {
            $key = $strategy->key();

            if ($key !== $chosen && $fields->has($key)) {
                $submitted[$key] = self::harmlessLeftovers($fields->get($key), is_array($submitted[$key] ?? null) ? $submitted[$key] : [], $strategy);
            }
        }

        return $submitted;
    }

    /**
     * What the hidden fields of a strategy not chosen sent, for the next look at the page (a refused save, a preview): kept
     * as typed, except what the strategy would refuse or was not sent - that is back to what the page came with. So a
     * leftover never refuses the save, and choosing the strategy later never shows empty fields.
     *
     * @param FormInterface<mixed> $fields
     * @param array<mixed> $submitted
     *
     * @return array<string, mixed>
     */
    private static function harmlessLeftovers(FormInterface $fields, array $submitted, LeagueRule $strategy): array
    {
        $kept = [];

        foreach ($strategy->paramsSchema() as $param) {
            $value = $submitted[$param->name] ?? null;

            // A box not ticked is not sent
            if ($param->type === LeagueRuleParam::BOOL) {
                $kept[$param->name] = is_string($value) ? $value : null;

                continue;
            }

            $field = $fields->get($param->name);
            $kept[$param->name] = is_string($value) && self::isAccepted($param, $field, $value) ? $value : $field->getViewData();
        }

        return $kept;
    }

    /**
     * Whether the field can read the text (its own transformers, as Form::submit() asks them) and the strategy takes it.
     *
     * @param FormInterface<mixed> $field
     */
    private static function isAccepted(LeagueRuleParam $param, FormInterface $field, string $text): bool
    {
        $value = $text;

        try {
            foreach ([...array_reverse($field->getConfig()->getViewTransformers()), ...array_reverse($field->getConfig()->getModelTransformers())] as $transformer) {
                $value = $transformer->reverseTransform($value);
            }

            $param->check($value, $param->name);
        } catch (TransformationFailedException | InvalidLeagueRules) {
            return false;
        }

        return true;
    }

    /**
     * One strategy's params as a compound field (named after the strategy key, or `$name`), a field per schema param. The
     * page hides a strategy's fields until it is chosen, and a browser holds a form back for a wrong hidden field without
     * a word: none of them has a rule the browser checks (`required`, `min`, `max`, `type="number"`), the strategy checks
     * them on the server and the refusal lands on the field. A choice nobody made is the strategy's default, shown as
     * chosen - `$param->default` stands for an absent value both ways.
     * `$key` turns a label's key into the one to show (a league's round twin - LeagueWords).
     *
     * @param FormBuilderInterface<*> $root
     * @param null|\Closure(string): string $key
     *
     * @return FormBuilderInterface<mixed>
     */
    public static function strategyParams(FormBuilderInterface $root, LeagueRule $strategy, null|string $name = null, null|string $translationPrefix = null, null|\Closure $key = null, null|string $translationDomain = null): FormBuilderInterface
    {
        $prefix = $translationPrefix ?? $strategy->translationPrefix();
        $key ??= static fn (string $id): string => $id;
        // A parent with `translation_domain: false` (a division named by the organiser) would leave these labels untranslated
        $params = $root->create($name ?? $strategy->key(), FormType::class, ['label' => false] + ($translationDomain !== null ? ['translation_domain' => $translationDomain] : []));

        foreach ($strategy->paramsSchema() as $param) {
            $label = $key($prefix . '.params.' . $param->name);
            $help = match (true) {
                $param->withHelp => $key($prefix . '.params_help.' . $param->name),
                $param->type === LeagueRuleParam::SECONDS => 'league_manage.rules.seconds_help',
                default => null,
            };

            match ($param->type) {
                LeagueRuleParam::BOOL => $params->add($param->name, CheckboxType::class, [
                    'required' => false,
                    'label' => $label,
                ]),
                LeagueRuleParam::CHOICE => $params->add(
                    $params->create($param->name, ChoiceType::class, [
                        'choices' => array_combine($param->choices, $param->choices),
                        'choice_label' => static fn (string $value): string => $key($prefix . '.choices.' . $param->name . '.' . $value),
                        'expanded' => true,
                        'label' => $label,
                        'required' => false,
                        'placeholder' => false,
                        'empty_data' => $param->default,
                    ])->addModelTransformer(new CallbackTransformer(
                        static fn (mixed $value): mixed => $value ?? $param->default,
                        static fn (mixed $value): mixed => $value,
                    )),
                ),
                LeagueRuleParam::TEXT => $params->add(
                    $params->create($param->name, TextType::class, [
                        'required' => false,
                        'label' => $label,
                        'help' => $help,
                        // No maxlength in the browser: a hidden (not chosen) field never blocks the save - the strategy checks it
                        'attr' => ['style' => 'max-width: 24rem;'],
                    ])->addModelTransformer(new CallbackTransformer(
                        static fn (mixed $text): string => is_string($text) ? $text : '',
                        static fn (mixed $text): string => is_string($text) ? $text : '',
                    )),
                ),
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

                            // Commas / semicolons part the places (an empty piece = a place left empty, as the points
                            // editor keeps it); spaces and tabs inside a piece part them too (a pasted spreadsheet row)
                            $items = [];

                            foreach (preg_split('/[,;]/', $text) ?: [] as $piece) {
                                $words = preg_split('/\s+/', trim($piece), flags: PREG_SPLIT_NO_EMPTY) ?: [];
                                array_push($items, ...($words === [] ? [''] : $words));
                            }

                            while ($items !== [] && $items[array_key_last($items)] === '') {
                                array_pop($items);
                            }

                            $list = [];

                            foreach ($items as $index => $item) {
                                if ($item === '') {
                                    // Never shift the later places up: the organiser says what place N gets
                                    throw new TransformationFailedException(sprintf('Place %d is empty.', $index + 1), invalidMessage: 'league_manage.rules.errors.int_list_gap', invalidMessageParameters: ['%place%' => $index + 1]);
                                }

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
                default => $params->add($param->name, WholeNumberTextType::class, [
                    'required' => false,
                    'label' => $label,
                    'help' => $help,
                    'attr' => ['style' => 'max-width: 8rem;'],
                ]),
            };
        }

        return $params;
    }
}
