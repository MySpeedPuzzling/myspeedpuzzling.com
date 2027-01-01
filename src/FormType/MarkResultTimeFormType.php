<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Controller\Admin\SuspiciousTimes\TimeVerificationController;
use SpeedPuzzling\Web\FormData\MarkResultTimeFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;

/**
 * "Needs verification" on a result's own window (MarkResultTimeController) - a moderators' page, in English
 *
 * @extends AbstractType<MarkResultTimeFormData>
 */
final class MarkResultTimeFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('note', TextareaType::class, [
            'label' => 'Note for the player',
            'help' => 'The player reads it exactly as you type it.',
            'required' => false,
            'attr' => [
                'rows' => 3,
                'maxlength' => TimeVerificationController::NOTE_MAX_LENGTH,
            ],
            'constraints' => [
                new Length(max: TimeVerificationController::NOTE_MAX_LENGTH),
            ],
        ]);

        $builder->add('fingerprint', HiddenType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MarkResultTimeFormData::class,
            'translation_domain' => false,
            // The only field, and it may stay empty
            'field_marks' => true,
        ]);
    }
}
