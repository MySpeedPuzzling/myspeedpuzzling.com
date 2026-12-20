<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\FormData\RankingSettingsFormData;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRound;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingTogether;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The settings of a ranking over time, generic over the strategies a ranking may use (RankingRuleBook) as the season's
 * rules form is over its own.
 *
 * @extends AbstractType<RankingSettingsFormData>
 */
final class RankingSettingsFormType extends AbstractType
{
    public function __construct(
        private readonly RankingRuleBook $ruleBook,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<LeagueHomeChoice> $homes */
        $homes = $options['homes'];
        /** @var array<string, RankingRound> $rounds */
        $rounds = $options['rounds'];

        $builder->add('name', TextType::class, [
            'label' => 'league_ranking.form.name',
            'constraints' => [new NotBlank(message: $this->translator->trans('league_ranking.form.name_required')), new Length(max: League::NAME_MAX_LENGTH)],
            'attr' => ['maxlength' => League::NAME_MAX_LENGTH],
        ]);
        $builder->add('slug', TextType::class, [
            'required' => false,
            'label' => 'league_manage.form.slug',
            'help' => 'league_ranking.form.slug_help',
            'attr' => ['maxlength' => 100],
        ]);
        $builder->add('description', TextareaType::class, [
            'required' => false,
            'label' => 'league_ranking.form.description',
            'constraints' => [new Length(max: League::DESCRIPTION_MAX_LENGTH)],
            'attr' => ['rows' => 3, 'maxlength' => League::DESCRIPTION_MAX_LENGTH],
        ]);
        $builder->add('home', ChoiceType::class, [
            'label' => 'league_ranking.form.home',
            'help' => 'league_ranking.form.home_help',
            'choices' => array_column(array_map(static fn (LeagueHomeChoice $home): array => [$home->value(), $home->value()], $homes), 0, 1),
            'choice_label' => static function (string $value) use ($homes): string {
                foreach ($homes as $home) {
                    if ($home->value() === $value) {
                        return $home->name;
                    }
                }

                return $value;
            },
            'choice_translation_domain' => false,
            'constraints' => [new NotBlank(message: $this->translator->trans('league_ranking.form.home_required'))],
        ]);
        self::family($builder, 'scoring', $this->ruleBook->scorings());
        self::family($builder, 'period', $this->ruleBook->periods());
        $builder->add('eventCounts', EnumType::class, [
            'class' => RankingEventCounts::class,
            'expanded' => true,
            'label' => 'league_ranking.form.event_counts',
            'choice_label' => static fn (RankingEventCounts $counts): string => 'league_ranking.form.event_counts_choice.' . $counts->value,
        ]);
        $builder->add('best', IntegerType::class, [
            'required' => false,
            'label' => 'league_ranking.form.best',
            'help' => 'league_ranking.form.best_help',
            'constraints' => [new Range(min: 1, max: BestNCountPolicy::WEEKS_MAX)],
            'attr' => ['style' => 'max-width: 8rem;', 'inputmode' => 'numeric'],
        ]);
        $builder->add('needed', IntegerType::class, [
            'required' => false,
            'label' => 'league_ranking.form.needed',
            'help' => 'league_ranking.form.needed_help',
            'constraints' => [new Range(min: 1, max: BestNCountPolicy::WEEKS_MAX)],
            'attr' => ['style' => 'max-width: 8rem;', 'inputmode' => 'numeric'],
        ]);
        $builder->add('together', EnumType::class, [
            'class' => RankingTogether::class,
            'expanded' => true,
            'label' => 'league_ranking.form.together',
            'choice_label' => static fn (RankingTogether $together): string => 'league_ranking.form.together_choice.' . $together->value,
        ]);
        $builder->add('rounds', ChoiceType::class, [
            'required' => false,
            'multiple' => true,
            'expanded' => true,
            'label' => 'league_ranking.form.rounds',
            'choices' => array_combine(array_keys($rounds), array_keys($rounds)),
            'choice_label' => static fn (string $id): string => $rounds[$id]->eventName . ' · ' . $rounds[$id]->roundName,
            'choice_translation_domain' => false,
            // Published or taken back while the page was open: nothing to refuse
            'invalid_message' => 'league_ranking.form.rounds_changed',
        ]);
        // Only the chosen strategies' fields are read: what the hidden ones of the others hold never refuses the save
        $families = ['scoring' => $this->ruleBook->scorings(), 'period' => $this->ruleBook->periods()];
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($families): void {
            $submitted = $event->getData();

            if (!is_array($submitted)) {
                return;
            }

            foreach ($families as $family => $strategies) {
                $chosen = is_string($submitted[$family] ?? null) ? $submitted[$family] : null;
                $params = is_array($submitted[$family . 'Params'] ?? null) ? $submitted[$family . 'Params'] : [];
                $submitted[$family . 'Params'] = LeagueRulesFormType::withHarmlessLeftovers($event->getForm()->get($family . 'Params'), $params, $strategies, $chosen);
            }

            $event->setData($submitted);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RankingSettingsFormData::class,
            'homes' => [],
            'rounds' => [],
        ]);
        $resolver->setAllowedTypes('homes', 'array');
        $resolver->setAllowedTypes('rounds', 'array');
    }

    /**
     * @param FormBuilderInterface<*> $builder
     * @param array<string, LeagueRule> $strategies
     */
    private static function family(FormBuilderInterface $builder, string $family, array $strategies): void
    {
        $builder->add($family, ChoiceType::class, [
            'expanded' => true,
            'label' => 'league_ranking.form.' . $family,
            'choices' => array_combine(array_keys($strategies), array_keys($strategies)),
            'choice_label' => static fn (string $key): string => RankingRulesInWords::nameKey($strategies[$key]),
            'choice_attr' => static fn (string $key): array => ['data-rule-help' => RankingRulesInWords::helpKey($strategies[$key])],
            'constraints' => [new NotBlank()],
        ]);
        $params = $builder->create($family . 'Params', FormType::class, ['label' => false]);

        foreach ($strategies as $strategy) {
            $params->add(LeagueRulesFormType::strategyParams($builder, $strategy, translationPrefix: RankingRulesInWords::rankingKey($strategy->translationPrefix())));
        }

        $builder->add($params);
    }
}
