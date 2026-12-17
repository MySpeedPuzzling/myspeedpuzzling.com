<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CompetitionStanding;
use SpeedPuzzling\Web\FormData\CompetitionStandingFormData;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\StandingDropTiming;
use SpeedPuzzling\Web\Value\StandingMissing;
use SpeedPuzzling\Web\Value\StandingMode;
use SpeedPuzzling\Web\Value\StandingOrder;
use SpeedPuzzling\Web\Value\StandingRules;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Only the event's own rounds are offered (option `rounds`: id => label) - any other id is an invalid choice. The
 * category of each round is shown in its label; the handler refuses a round of another category.
 *
 * Option `divisions` (real events L2a, id => label): the event's divisions - the "Division" select is there only when the
 * event has some (an event without divisions gets the form as before).
 *
 * Option `stages_available` (competition toolkit v2 S5): false = the event has no bracket of any category - the
 * "Final classification across the bracket" choice is disabled (the handler refuses it for a category without one).
 *
 * @extends AbstractType<CompetitionStandingFormData>
 */
final class CompetitionStandingFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $roundLabels */
        $roundLabels = $options['rounds'];
        $roundIds = array_map('strval', array_keys($roundLabels));
        /** @var array<string, string> $roundCategories */
        $roundCategories = $options['round_categories'];

        $builder->add('name', TextType::class, [
            'label' => 'competition_standing.form.name',
            'help' => 'competition_standing.form.name_help',
            'attr' => ['maxlength' => CompetitionStanding::NAME_MAX_LENGTH],
        ]);

        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'expanded' => true,
            'label' => 'competition_standing.form.category',
            'choice_label' => static fn (RoundCategory $category): string => 'competition.round.category.' . $category->value,
        ]);

        $builder->add('mode', EnumType::class, [
            'class' => StandingMode::class,
            'expanded' => true,
            'label' => 'competition_toolkit.standings.mode.label',
            'choice_label' => static fn (StandingMode $mode): string => 'competition_toolkit.standings.mode.' . $mode->value,
            'choice_attr' => static fn (StandingMode $mode): array => $mode === StandingMode::Stages && $options['stages_available'] === false ? ['disabled' => 'disabled'] : [],
        ]);

        $builder->add('numberedAcrossStages', CheckboxType::class, [
            'required' => false,
            'label' => 'competition_toolkit.standings.numbered',
            'help' => 'competition_toolkit.standings.numbered_help',
        ]);

        $builder->add('roundIds', ChoiceType::class, [
            'choices' => array_combine($roundIds, $roundIds),
            'choice_label' => static fn (string $roundId): string => $roundLabels[$roundId] ?? $roundId,
            // The page shows the rounds of the chosen category only (CSS)
            'choice_attr' => static fn (string $roundId): array => ['data-category' => $roundCategories[$roundId] ?? ''],
            'choice_translation_domain' => false,
            'multiple' => true,
            'expanded' => true,
            'label' => 'competition_standing.form.rounds',
            'help' => 'competition_standing.form.rounds_help',
        ]);

        /** @var array<string, string> $divisionLabels */
        $divisionLabels = $options['divisions'];

        if ($divisionLabels !== []) {
            $divisionIds = array_map('strval', array_keys($divisionLabels));

            $builder->add('divisionId', ChoiceType::class, [
                'choices' => array_combine($divisionIds, $divisionIds),
                'choice_label' => static fn (string $divisionId): string => $divisionLabels[$divisionId] ?? $divisionId,
                'choice_translation_domain' => false,
                'required' => false,
                'placeholder' => 'standing_division.form.everybody',
                'label' => 'standing_division.form.label',
                'help' => 'standing_division.form.help',
            ]);
        }

        $builder->add('countBest', IntegerType::class, [
            'required' => false,
            'label' => 'competition_standing.form.count_best',
            'help' => 'competition_standing.form.count_best_help',
            'attr' => ['min' => 1, 'max' => StandingRules::COUNT_BEST_MAX, 'inputmode' => 'numeric'],
        ]);

        $builder->add('dropTiming', EnumType::class, [
            'class' => StandingDropTiming::class,
            'expanded' => true,
            'label' => 'competition_standing.form.drop_timing',
            'choice_label' => static fn (StandingDropTiming $timing): string => 'competition_standing.drop_timing.' . $timing->value,
        ]);

        $builder->add('penaltySecondsPerPiece', IntegerType::class, [
            'label' => 'competition_standing.form.penalty',
            'help' => 'competition_standing.form.penalty_help',
            'attr' => ['min' => 0, 'max' => StandingRules::PENALTY_MAX, 'inputmode' => 'numeric'],
        ]);

        $builder->add('penaliseFinishedMissing', CheckboxType::class, [
            'required' => false,
            'label' => 'finished_missing.standing_form.penalise',
            'help' => 'finished_missing.standing_form.penalise_help',
        ]);

        $builder->add('orderRule', EnumType::class, [
            'class' => StandingOrder::class,
            'expanded' => true,
            'label' => 'competition_standing.form.order',
            'choice_label' => static fn (StandingOrder $order): string => 'competition_standing.order.' . $order->value,
        ]);

        $builder->add('missingRule', EnumType::class, [
            'class' => StandingMissing::class,
            'expanded' => true,
            'label' => 'competition_toolkit.standings.missing_rule.label',
            'choice_label' => static fn (StandingMissing $missing): string => 'competition_toolkit.standings.missing_rule.' . $missing->value,
        ]);

        // "Count the best N" is a sum-only field the page hides in stages mode - ignore its value there, as a division
        // is ignored (the internal API, which has no hidden fields, still gets the handler's refusal)
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();

            if ($data instanceof CompetitionStandingFormData && $data->mode === StandingMode::Stages) {
                $data->countBest = null;
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CompetitionStandingFormData::class,
        ]);
        $resolver->setRequired('rounds');
        $resolver->setAllowedTypes('rounds', 'array');
        $resolver->setDefault('round_categories', []);
        $resolver->setAllowedTypes('round_categories', 'array');
        $resolver->setDefault('divisions', []);
        $resolver->setAllowedTypes('divisions', 'array');
        $resolver->setDefault('stages_available', false);
        $resolver->setAllowedTypes('stages_available', 'bool');
    }
}
