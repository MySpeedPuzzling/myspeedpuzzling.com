<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\RegistrationQuestionFormData;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<RegistrationQuestionFormData>
 */
final class RegistrationQuestionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('label', TextType::class, [
            'label' => 'registration_question.form.label',
            'help' => 'registration_question.form.label_help',
            'attr' => ['maxlength' => RegistrationQuestion::LABEL_MAX_LENGTH, 'autocomplete' => 'off'],
        ]);

        $builder->add('help', TextareaType::class, [
            'label' => 'registration_question.form.help',
            'help' => 'registration_question.form.help_help',
            'required' => false,
            'attr' => ['maxlength' => RegistrationQuestion::HELP_MAX_LENGTH, 'rows' => 3],
        ]);

        // Fixed once the question is saved: another kind is another question
        if ($options['is_new'] === true) {
            $builder->add('kind', EnumType::class, [
                'class' => RegistrationQuestionKind::class,
                'choices' => RegistrationQuestionFormData::KINDS,
                'label' => 'registration_question.form.kind',
                'choice_label' => static fn (RegistrationQuestionKind $kind): string => 'registration_question.kind.' . $kind->value,
                'expanded' => true,
                'big_marks' => true,
            ]);
        }

        /** @var array<string, string> $rounds */
        $rounds = $options['rounds'];

        // Only where people choose their rounds
        if ($rounds !== []) {
            $builder->add('onlyChosenRounds', ChoiceType::class, [
                'label' => 'registration_question.form.who',
                'choices' => ['registration_question.form.everybody' => false, 'registration_question.form.some_rounds' => true],
                'expanded' => true,
            ]);
            $builder->add('roundIds', ChoiceType::class, [
                'label' => 'registration_question.form.which_rounds',
                'choices' => array_flip($rounds),
                'choice_label' => static fn (string $id): string => $rounds[$id],
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ]);
        }

        $builder->add('isRequired', CheckboxType::class, [
            'label' => 'registration_question.form.required',
            'required' => false,
        ]);

        $builder->add('mayStayOpen', CheckboxType::class, [
            'label' => 'registration_question.form.may_stay_open',
            'help' => 'registration_question.form.may_stay_open_help',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RegistrationQuestionFormData::class,
            'is_new' => true,
            // The event's rounds, id => name; none = everybody is asked
            'rounds' => [],
        ]);
        $resolver->setAllowedTypes('is_new', 'bool');
        $resolver->setAllowedTypes('rounds', 'array');
    }
}
