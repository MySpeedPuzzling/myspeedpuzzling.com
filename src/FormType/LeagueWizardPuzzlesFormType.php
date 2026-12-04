<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\LeagueWizardPuzzlesFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * "Which puzzle each night?" (creation-wizard.md "A league", J15) - a group per division.
 *
 * @extends AbstractType<LeagueWizardPuzzlesFormData>
 */
final class LeagueWizardPuzzlesFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('groups', CollectionType::class, [
            'entry_type' => LeagueWizardPuzzleGroupFormType::class,
            'entry_options' => ['competition_id' => $options['competition_id']],
            'label' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardPuzzlesFormData::class,
        ]);
        $resolver->setRequired('competition_id');
        $resolver->setAllowedTypes('competition_id', 'string');
    }
}
