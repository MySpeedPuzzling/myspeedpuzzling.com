<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormData\EventWizardDateRoundFormData;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One more round of "Rounds on each date" (EventWizardDatesFormType's `moreRounds`) - the fields of the first round in
 * one compact row; validated by the parent with the first round's rules
 *
 * @extends AbstractType<EventWizardDateRoundFormData>
 */
final class EventWizardDateRoundFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'label' => 'event_wizard.puzzle.who_competes',
            'choice_label' => static fn (RoundCategory $category): string => EventWizardDatesFormType::categoryLabel($category),
            'required' => false,
            'placeholder' => false,
        ]);

        $builder->add('startTime', TextType::class, [
            'label' => 'event_wizard.basics.start_time',
            'required' => false,
            'attr' => ['placeholder' => 'event_wizard_series.dates.start_time_example', 'autocomplete' => 'off', 'class' => 'date-picker', 'data-datepicker-options' => EventWizardDatesFormType::TIME_PICKER_OPTIONS],
        ]);

        $builder->add('minutesLimit', IntegerType::class, [
            'label' => 'competition.round.form.minutes_limit',
            'required' => false,
            'attr' => ['min' => 1, 'step' => 1, 'inputmode' => 'numeric'],
        ]);

        $builder->add('teamSize', IntegerType::class, [
            'label' => 'event_wizard.puzzle.team_size',
            'required' => false,
            'attr' => ['min' => CompetitionRound::TEAM_SIZE_MIN, 'max' => CompetitionRound::TEAM_SIZE_MAX, 'step' => 1, 'inputmode' => 'numeric'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardDateRoundFormData::class,
            'empty_data' => static fn (): EventWizardDateRoundFormData => new EventWizardDateRoundFormData(),
        ]);
    }
}
