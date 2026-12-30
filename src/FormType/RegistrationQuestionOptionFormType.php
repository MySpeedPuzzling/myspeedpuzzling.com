<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\RegistrationQuestionOptionFormData;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<RegistrationQuestionOptionFormData>
 */
final class RegistrationQuestionOptionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('id', HiddenType::class);
        $builder->add('label', TextType::class, [
            'label' => 'registration_question.form.option',
            'required' => false,
            'attr' => ['maxlength' => RegistrationQuestion::OPTION_MAX_LENGTH, 'autocomplete' => 'off', 'enterkeyhint' => 'next'],
        ]);
        $builder->add('renameOf', HiddenType::class);
        // Only printed where it is asked (registration_questions/_option_row.html.twig)
        $builder->add('rename', ChoiceType::class, [
            'choices' => [RegistrationQuestionOptionFormData::SAME, RegistrationQuestionOptionFormData::ANOTHER],
            'expanded' => true,
            'required' => false,
            'placeholder' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => RegistrationQuestionOptionFormData::class]);
    }
}
