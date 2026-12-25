<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormData\OnlineEveningRoundFormData;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One round of "An online evening": who competes, the start, the time limit, a teams round's size and its one puzzle -
 * the wizard's own picker (EventWizardPuzzleSlotFormType: "Find the puzzle", the brand path, a new puzzle by name and
 * pieces).
 *
 * @extends AbstractType<OnlineEveningRoundFormData>
 */
final class OnlineEveningRoundFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'label' => 'event_wizard.puzzle.who_competes',
            'choice_label' => static fn (RoundCategory $category): string => EventWizardDatesFormType::categoryLabel($category),
            'placeholder' => false,
            'attr' => ['data-evening-field' => 'category', 'data-action' => 'change->online-evening#category'],
        ]);

        $builder->add('startTime', TextType::class, [
            'label' => 'event_wizard.basics.start_time',
            'attr' => [
                'placeholder' => '19:00',
                'autocomplete' => 'off',
                'inputmode' => 'numeric',
                'class' => 'date-picker',
                'data-datepicker-options' => EventWizardDatesFormType::TIME_PICKER_OPTIONS,
                'data-evening-field' => 'startTime',
                'data-start-time-hint-target' => 'field',
            ],
        ]);

        $builder->add('minutesLimit', IntegerType::class, [
            'label' => 'competition.round.form.minutes_limit',
            'field_mark' => FieldMark::None,
            'attr' => ['min' => 1, 'max' => 1440, 'step' => 1, 'inputmode' => 'numeric', 'data-evening-field' => 'minutesLimit'],
        ]);

        $builder->add('teamSize', IntegerType::class, [
            'label' => 'event_wizard.puzzle.team_size',
            'required' => false,
            'field_mark' => FieldMark::None,
            'attr' => ['min' => CompetitionRound::TEAM_SIZE_MIN, 'max' => CompetitionRound::TEAM_SIZE_MAX, 'step' => 1, 'inputmode' => 'numeric', 'data-evening-field' => 'teamSize'],
        ]);

        $builder->add('puzzle', EventWizardPuzzleSlotFormType::class, [
            'competition_id' => $options['competition_id'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OnlineEveningRoundFormData::class,
            'empty_data' => static fn (): OnlineEveningRoundFormData => new OnlineEveningRoundFormData(),
            'label' => false,
        ]);
        $resolver->setRequired('competition_id');
        $resolver->setAllowedTypes('competition_id', 'string');
    }
}
