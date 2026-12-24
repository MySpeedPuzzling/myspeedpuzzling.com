<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EditHiddenResultFormData;
use SpeedPuzzling\Web\Value\HiddenResultKind;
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
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Edit" of a waiting hidden result (docs/features/hidden-results.md §17) - a small form of its own, never the add form
 * (the add path stays untouched): the fields of the result's kind only. Finished: the time; unfinished: the pieces
 * placed + the optional total; both: first try, unboxed; every kind: the day and the comment. Who puzzled and the
 * photos are not here - the page says to delete and add again for those.
 *
 * @extends AbstractType<EditHiddenResultFormData>
 */
final class EditHiddenResultFormType extends AbstractType
{
    public function __construct(
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $kind = $options['kind'];
        assert($kind instanceof HiddenResultKind);

        if ($kind !== HiddenResultKind::Relax) {
            foreach (['timeHours' => 999, 'timeMinutes' => 59, 'timeSeconds' => 59] as $field => $max) {
                $builder->add($field, NumberType::class, [
                    'label' => false,
                    'required' => false,
                    'html5' => true,
                    'empty_data' => '0',
                    'attr' => [
                        'min' => 0,
                        'max' => $max,
                        'class' => 'form-control text-center time-input',
                        'inputmode' => 'numeric',
                    ],
                ]);
            }

            if ($kind === HiddenResultKind::Unfinished) {
                $builder->add('piecesPlaced', TextType::class, [
                    'label' => 'unfinished_result.form.pieces_placed',
                    'required' => true,
                    'attr' => [
                        'inputmode' => 'numeric',
                        'pattern' => '[0-9]*',
                        'maxlength' => 6,
                        'autocomplete' => 'off',
                    ],
                ]);
            }

            $builder->add('firstAttempt', CheckboxType::class, [
                'label' => 'forms.first_attempt',
                'required' => false,
                'help' => 'forms.first_attempt_help',
            ]);

            $builder->add('unboxed', CheckboxType::class, [
                'label' => 'forms.unboxed',
                'required' => false,
                'help' => 'forms.unboxed_help',
            ]);
        }

        $builder->add('finishedAt', DateType::class, [
            'label' => 'forms.date_finished',
            'required' => false,
            'widget' => 'single_text',
            'format' => 'dd.MM.yyyy',
            'html5' => false,
            'input' => 'datetime_immutable',
            'input_format' => 'd.m.Y',
        ]);

        $builder->add('comment', TextareaType::class, [
            'label' => 'forms.comment',
            'required' => false,
        ]);

        // What the add form asks of the same kind before anything is dispatched: a finished time needs a time, an
        // unfinished one the pieces placed (the rest - range, PPM, first try - is the handler's, as at the save)
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($kind): void {
            $form = $event->getForm();
            $data = $form->getData();
            assert($data instanceof EditHiddenResultFormData);

            if ($kind === HiddenResultKind::Finished && $data->hasTime() === false) {
                $form->get('timeMinutes')->addError(new FormError($this->translator->trans('forms.time_required')));
            }

            if ($kind === HiddenResultKind::Unfinished && ($data->piecesPlacedCount() ?? 0) < 1) {
                $form->get('piecesPlaced')->addError(new FormError($this->translator->trans('unfinished_result.form.pieces_required')));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EditHiddenResultFormData::class,
        ]);
        $resolver->setRequired('kind');
        $resolver->setAllowedTypes('kind', HiddenResultKind::class);
        // The star of a finished result stands at its time, whose name is written by hand
        $resolver->setDefault('field_marks', static fn (Options $options): null|bool => $options['kind'] === HiddenResultKind::Finished ? true : null);
    }
}
