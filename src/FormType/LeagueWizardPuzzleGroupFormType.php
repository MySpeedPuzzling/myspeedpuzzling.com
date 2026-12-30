<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\LeagueWizardPuzzleGroupFormData;
use SpeedPuzzling\Web\Value\FieldMark;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One division's puzzles in the league wizard (LeagueWizardPuzzleGroupFormData) - the event wizard's own puzzle picker
 * (EventWizardPuzzleSlotFormType: catalogue search, brand + puzzle, a new puzzle by name and pieces) for each slot.
 *
 * @extends AbstractType<LeagueWizardPuzzleGroupFormData>
 */
final class LeagueWizardPuzzleGroupFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var string $competitionId */
        $competitionId = $options['competition_id'];

        $builder->add('mode', ChoiceType::class, [
            'label' => 'league_wizard.puzzles.mode',
            // It always has an answer: every field of the page may stay empty
            'field_mark' => FieldMark::None,
            'expanded' => true,
            'choices' => [
                'league_wizard.puzzles.mode_keep' => LeagueWizardPuzzleGroupFormData::KEEP,
                'league_wizard.puzzles.mode_later' => LeagueWizardPuzzleGroupFormData::LATER,
                'league_wizard.puzzles.mode_weekly' => LeagueWizardPuzzleGroupFormData::WEEKLY,
                'league_wizard.puzzles.mode_pool' => LeagueWizardPuzzleGroupFormData::POOL,
            ],
        ]);

        foreach (['poolShown', 'poolKept'] as $name) {
            $builder->add($name, CollectionType::class, [
                'entry_type' => HiddenType::class,
                'label' => false,
                'allow_add' => true,
                'allow_delete' => true,
            ]);
        }

        foreach (['pool', 'weekly'] as $name) {
            $builder->add($name, CollectionType::class, [
                'entry_type' => EventWizardPuzzleSlotFormType::class,
                'entry_options' => ['competition_id' => $competitionId],
                'label' => false,
            ]);
            $builder->add($name . 'Ids', CollectionType::class, [
                'entry_type' => HiddenType::class,
                'label' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardPuzzleGroupFormData::class,
            'label' => false,
        ]);
        $resolver->setRequired('competition_id');
        $resolver->setAllowedTypes('competition_id', 'string');
    }
}
