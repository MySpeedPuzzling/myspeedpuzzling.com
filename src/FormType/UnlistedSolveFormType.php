<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\FormData\UnlistedSolveFormData;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add a solve" and "Edit" on a puzzle only the player sees (docs/features/data-import/unlisted-puzzles.md "A solve by hand").
 * Nothing of the add-result form is used or changed.
 *
 * @extends AbstractType<UnlistedSolveFormData>
 */
final class UnlistedSolveFormType extends AbstractType
{
    public function __construct(
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['timeHours' => 999, 'timeMinutes' => 59, 'timeSeconds' => 59] as $field => $max) {
            $builder->add($field, NumberType::class, [
                'label' => false,
                'required' => false,
                'html5' => true,
                'empty_data' => '0',
                'attr' => ['min' => 0, 'max' => $max, 'class' => 'form-control text-center time-input', 'inputmode' => 'numeric', 'onfocus' => 'this.select()'],
            ]);
        }

        $builder->add('finishedAt', DateType::class, [
            'label' => 'forms.date_finished',
            'help' => 'unlisted_puzzles.solve.date_help',
            'required' => false,
            'widget' => 'single_text',
            'format' => 'dd.MM.yyyy',
            'html5' => false,
            'input' => 'datetime_immutable',
            'input_format' => 'd.m.Y',
        ]);

        $builder->add('people', TextType::class, [
            'label' => 'copuzzler_picker.who_with',
            'help' => 'unlisted_puzzles.solve.people_help',
            'required' => false,
            'attr' => ['autocomplete' => 'off', 'maxlength' => 1000],
        ]);

        $builder->add('firstAttempt', CheckboxType::class, [
            'label' => 'forms.first_attempt',
            'help' => 'forms.first_attempt_help',
            'required' => false,
        ]);

        $builder->add('comment', TextareaType::class, [
            'label' => 'forms.comment',
            'help' => 'unlisted_puzzles.solve.comment_help',
            'required' => false,
            'attr' => ['maxlength' => UnlistedSolve::COMMENT_MAX_LENGTH],
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $data = $event->getData();

            if ($data instanceof UnlistedSolveFormData === false) {
                return;
            }

            // Where the day begins first it is 14 hours later than here: nobody's own "today" is refused
            if ($data->finishedAt !== null && $data->finishedAt->format('Y-m-d') > $this->clock->now()->modify('+14 hours')->format('Y-m-d')) {
                $form->get('finishedAt')->addError(new FormError($this->translator->trans('mark_solved.when.error.future')));
            }

            $names = $data->names();

            if (count($names) > UnlistedSolve::MAX_PEOPLE) {
                $form->get('people')->addError(new FormError($this->translator->trans('unlisted_puzzles.solve.too_many_people', ['%max%' => UnlistedSolve::MAX_PEOPLE])));
            }

            foreach ($names as $name) {
                if (mb_strlen($name) > UnlistedSolve::NAME_MAX_LENGTH) {
                    $form->get('people')->addError(new FormError($this->translator->trans('unlisted_puzzles.solve.name_too_long', ['%max%' => UnlistedSolve::NAME_MAX_LENGTH])));

                    break;
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => UnlistedSolveFormData::class]);
    }

    public function getBlockPrefix(): string
    {
        return 'unlisted_solve';
    }
}
