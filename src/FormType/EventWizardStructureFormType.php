<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EventWizardStructureFormData;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The creation wizard's Structure templates (W-creation-wizard-research.md §3.5) - a GET form: "Next: start times" lists
 * the rounds EventWizardStructurePlanner generates from it, each with its own day and time to type
 * (EventWizardRoundStartsFormType); nothing is written before those are sent. Options (both for whom COMPETITION_TOOLKIT_MANAGE grants, W7):
 * - `advancement`: each stage's "top N of each go on" (advancement steps);
 * - `standings`: "add up the times per category" (a standing per category).
 *
 * @extends AbstractType<EventWizardStructureFormData>
 */
final class EventWizardStructureFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('template', EnumType::class, [
            'class' => EventWizardStructureTemplate::class,
            'label' => 'event_wizard.structure.template',
            'choice_label' => static fn (EventWizardStructureTemplate $template): string => 'event_wizard.entry.qualify_' . $template->value,
            'expanded' => true,
        ]);

        $builder->add('stages', CollectionType::class, [
            'entry_type' => EventWizardStageFormType::class,
            'entry_options' => ['label' => false, 'advancement' => $options['advancement']],
            'label' => false,
        ]);

        // Challenges (spws-wizard.md): the same row as a stage, with "challenges back to back" instead of a name
        $builder->add('blocks', CollectionType::class, [
            'entry_type' => EventWizardStageFormType::class,
            'entry_options' => ['label' => false, 'challenges' => true],
            'label' => false,
        ]);

        foreach (['solo', 'pairs', 'teams'] as $category) {
            $builder->add($category . 'Rounds', IntegerType::class, [
                'label' => 'event_wizard.structure.' . $category . '_rounds',
                'required' => false,
                'attr' => ['min' => 0, 'max' => EventWizardStructureFormData::CATEGORY_ROUNDS_MAX, 'inputmode' => 'numeric'],
            ]);
            $builder->add($category . 'Minutes', IntegerType::class, [
                'label' => 'competition.round.form.minutes_limit',
                'required' => false,
                'attr' => ['min' => 1, 'inputmode' => 'numeric'],
            ]);
        }

        $builder->add('teamSize', IntegerType::class, [
            'label' => 'event_wizard.puzzle.team_size',
            'required' => false,
            'attr' => ['min' => 2, 'max' => 20, 'inputmode' => 'numeric'],
        ]);

        if ($options['standings'] === true) {
            $builder->add('sumPerCategory', CheckboxType::class, [
                'label' => 'event_wizard.structure.sum_per_category',
                'help' => 'event_wizard.structure.sum_per_category_help',
                'required' => false,
            ]);
            // The standings' rules - each template its own group, so its defaults stay its own (spws-wizard.md)
            $builder->add('everyRoundRules', EventWizardStandingRulesFormType::class);
            $builder->add('challengesSum', CheckboxType::class, [
                'label' => 'event_wizard.structure.challenges.sum',
                'help' => 'event_wizard.structure.challenges.sum_help',
                'required' => false,
            ]);
            $builder->add('challengesRules', EventWizardStandingRulesFormType::class);
        }

        $builder->add('interleaved', ChoiceType::class, [
            'label' => 'event_wizard.structure.order',
            'choices' => [
                'event_wizard.structure.order_interleaved' => true,
                'event_wizard.structure.order_by_category' => false,
            ],
            'expanded' => true,
        ]);

        // A GET form: the generated rounds are listed for their start times next (nothing is written yet)
        $builder->add('build', SubmitType::class, [
            'label' => 'event_wizard.structure.build',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardStructureFormData::class,
            // A line that is used is filled in whole: no star and no "optional"
            'field_marks' => false,
            'advancement' => false,
            'standings' => false,
        ]);
        $resolver->setAllowedTypes('advancement', 'bool');
        $resolver->setAllowedTypes('standings', 'bool');
    }
}
