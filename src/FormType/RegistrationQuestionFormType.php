<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\RegistrationQuestionFormData;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<RegistrationQuestionFormData>
 */
final class RegistrationQuestionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // A ready-made question asks in everybody's own language: there is nothing to write
        if ($options['is_ready_made'] === false) {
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
        }

        // Fixed once the question is saved: another kind is another question
        if ($options['is_new'] === true && $options['is_ready_made'] === false) {
            $builder->add('kind', EnumType::class, [
                'class' => RegistrationQuestionKind::class,
                'choices' => RegistrationQuestionFormData::KINDS,
                'label' => 'registration_question.form.kind',
                'choice_label' => static fn (RegistrationQuestionKind $kind): string => 'registration_question.kind.' . $kind->value,
                'expanded' => true,
                'big_marks' => true,
            ]);
        }

        /** @var null|RegistrationQuestionKind $kind */
        $kind = $options['kind'];

        // A new question can still become any kind: the page shows what the chosen one asks for
        if ($kind === null || $kind->hasOptions()) {
            $builder->add('options', CollectionType::class, [
                'label' => 'registration_question.form.options',
                'entry_type' => RegistrationQuestionOptionFormType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'error_bubbling' => false,
                'required' => false,
            ]);
            // Before the collection reads them: the lines are numbered in the order they stand on the page
            $builder->get('options')->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $sent = $event->getData();
                $event->setData(is_array($sent) ? array_slice(array_values($sent), 0, RegistrationQuestion::MAX_OPTIONS_KEPT) : []);
            }, 10);
        }

        if ($kind === null || $kind === RegistrationQuestionKind::Number) {
            $builder->add('maxNumber', IntegerType::class, [
                'label' => 'registration_question.form.max_number',
                'help' => 'registration_question.form.max_number_help',
                'required' => false,
                'attr' => ['min' => 1, 'max' => RegistrationQuestion::NUMBER_MAX, 'inputmode' => 'numeric', 'class' => 'own-question-number'],
            ]);
        }

        if ($kind === null || $kind === RegistrationQuestionKind::People) {
            $builder->add('maxPeople', IntegerType::class, [
                'label' => 'registration_question.form.max_people',
                'attr' => ['min' => 1, 'max' => RegistrationQuestion::MAX_PEOPLE, 'inputmode' => 'numeric', 'class' => 'own-question-number'],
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
                // Sent by a page opened while there was nothing to choose yet
                'empty_data' => '0',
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
            'is_ready_made' => false,
            // Fixed already; null = chosen on the page
            'kind' => null,
            // The event's rounds, id => name; none = everybody is asked
            'rounds' => [],
        ]);
        $resolver->setAllowedTypes('is_new', 'bool');
        $resolver->setAllowedTypes('is_ready_made', 'bool');
        $resolver->setAllowedTypes('kind', ['null', RegistrationQuestionKind::class]);
        $resolver->setAllowedTypes('rounds', 'array');
    }
}
