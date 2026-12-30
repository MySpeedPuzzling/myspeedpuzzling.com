<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\CompetitionRegistrationFormData;
use SpeedPuzzling\Web\Value\RegistrationDivisionQuestion;
use SpeedPuzzling\Web\Value\RegistrationPhoneQuestion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<CompetitionRegistrationFormData>
 */
final class CompetitionRegistrationFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('registrationManaged', CheckboxType::class, [
            'label' => 'competition_registration.settings.managed',
            'help' => 'competition_registration.settings.managed_help',
            'required' => false,
        ]);

        $builder->add('capacity', IntegerType::class, [
            'label' => 'competition_registration.settings.capacity',
            'help' => 'competition_registration.settings.capacity_help',
            'required' => false,
            'attr' => ['min' => 1],
        ]);

        foreach (['opensAt' => 'opens_at', 'closesAt' => 'closes_at'] as $field => $key) {
            // Typed like a round's start: day and time in the zone below (CompetitionRoundFormType)
            $builder->add($field, DateTimeType::class, [
                'label' => 'competition_registration.settings.' . $key,
                'help' => 'competition_registration.settings.' . $key . '_help',
                'required' => false,
                'widget' => 'single_text',
                'html5' => false,
                'format' => 'dd.MM.yyyy HH:mm',
                'input' => 'datetime_immutable',
                'input_format' => 'd.m.Y H:i',
            ]);
        }

        $builder->add('timezone', TimezoneType::class, [
            'label' => 'competition_registration.settings.timezone',
            'help' => 'competition_registration.settings.timezone_help',
            'autocomplete' => true,
        ]);

        $builder->add('entryFeeText', TextType::class, [
            'label' => 'competition_registration.settings.entry_fee',
            'help' => 'competition_registration.settings.entry_fee_help',
            'required' => false,
        ]);

        // "People choose their rounds" (registration.md "Per round") - the places per round are the template's own fields
        $builder->add('registrationByRound', CheckboxType::class, [
            'label' => 'round_registration.settings.switch',
            'required' => false,
        ]);

        $builder->add('withoutAccount', CheckboxType::class, [
            'label' => 'guest_registration.settings.switch',
            'required' => false,
        ]);

        if ($options['has_divisions'] === true) {
            $builder->add('divisionQuestion', EnumType::class, [
                'class' => RegistrationDivisionQuestion::class,
                'label' => 'round_registration.settings.division',
                // A page opened before the event had divisions does not send it
                'empty_data' => RegistrationDivisionQuestion::Off->value,
                'choice_label' => static fn (RegistrationDivisionQuestion $question): string => 'round_registration.settings.division_question.' . $question->value,
            ]);
        }

        $builder->add('paymentInstructions', TextareaType::class, [
            'label' => 'competition_registration.settings.payment_instructions',
            'help' => 'competition_registration.settings.payment_instructions_help',
            'required' => false,
            'attr' => ['rows' => 4],
        ]);

        $builder->add('phoneQuestion', EnumType::class, [
            'class' => RegistrationPhoneQuestion::class,
            'label' => 'registration_phone.label',
            'help' => 'registration_phone.settings.help',
            // A page opened before the question was there does not send it
            'empty_data' => RegistrationPhoneQuestion::Off->value,
            'choice_label' => static fn (RegistrationPhoneQuestion $question): string => 'registration_phone.settings.question.' . $question->value,
        ]);

        $builder->add('privacyText', TextareaType::class, [
            'label' => 'registration_privacy.settings.text',
            'help' => 'registration_privacy.settings.text_help',
            'required' => false,
            'attr' => ['rows' => 6],
        ]);

        $builder->add('privacyTick', CheckboxType::class, [
            'label' => 'registration_privacy.settings.tick',
            'required' => false,
        ]);

        if ($options['has_own_questions'] === true) {
            $builder->add('answersUntil', DateType::class, [
                'label' => 'registration_question.settings.until',
                'help' => 'registration_question.settings.until_help',
                'required' => false,
                'widget' => 'single_text',
                'html5' => false,
                'format' => 'dd.MM.yyyy',
                'input' => 'datetime_immutable',
                'input_format' => 'd.m.Y',
            ]);
            // A page opened before the first question was there does not send it: the day stays as it is
            $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $submitted = $event->getData();

                if (is_array($submitted) && array_key_exists('answersUntil', $submitted) === false) {
                    $event->getForm()->remove('answersUntil');
                }
            });
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CompetitionRegistrationFormData::class,
            // Only an event with divisions is asked whether people name theirs
            'has_divisions' => false,
            'has_own_questions' => false,
        ]);
        $resolver->setAllowedTypes('has_divisions', 'bool');
        $resolver->setAllowedTypes('has_own_questions', 'bool');
    }
}
