<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\ParticipantNamesFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ParticipantNamesFormData>
 */
final class ParticipantNamesFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('shown', ChoiceType::class, [
            'expanded' => true,
            'label' => 'participant_names.shown_label',
            'choices' => [
                'participant_names.shown.full' => ParticipantNamesFormData::FULL,
                'participant_names.shown.after_event' => 'after_event',
                'participant_names.shown.always' => 'always',
            ],
        ]);

        $builder->add('order', ChoiceType::class, [
            'expanded' => true,
            'label' => 'participant_names.order_label',
            'choices' => [
                'participant_names.order.first_last' => 'first_last',
                'participant_names.order.last_first' => 'last_first',
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ParticipantNamesFormData::class,
        ]);
    }
}
