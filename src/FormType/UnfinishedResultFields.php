<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultRoundNotIdentified;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\SolvingTime;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The fields of "I didn't finish within the time limit" in the add and the edit-time form
 * (docs/features/competitions-management/unfinished-results-plan.md, step 4) - the same in both, and the one place that
 * turns the unfinished result's refusals (UnfinishedResult, the handlers) into errors on the right field.
 *
 * No field can ever invalidate a form by itself: a checkbox and text inputs (no number type, no constraint),
 * read only when the form is in Speed Puzzling mode with the switch on (the FormData's isUnfinished()) - a finished,
 * relax or collection save never looks at them.
 */
final class UnfinishedResultFields
{
    /**
     * @template TData
     * @param FormBuilderInterface<TData> $builder
     */
    public static function add(FormBuilderInterface $builder): void
    {
        $builder->add('unfinished', CheckboxType::class, [
            'label' => 'unfinished_result.form.switch',
            'required' => false,
        ]);

        $builder->add('piecesPlaced', TextType::class, [
            'label' => 'unfinished_result.form.pieces_placed',
            'required' => false,
            'field_mark' => FieldMark::Needed,
            'attr' => [
                'inputmode' => 'numeric',
                'pattern' => '[0-9]*',
                'maxlength' => 6,
                'autocomplete' => 'off',
            ],
        ]);

        // Asked only while the round has no time limit yet (unfinished-results-plan.md "Typed time limit")
        $builder->add('timeLimitMinutes', TextType::class, [
            'label' => 'unfinished_result.form.time_limit',
            'required' => false,
            'field_mark' => FieldMark::Needed,
            'attr' => [
                'inputmode' => 'numeric',
                'pattern' => '[0-9]*',
                'maxlength' => 3,
                'autocomplete' => 'off',
            ],
        ]);
    }

    /**
     * The checks the form makes itself (the domain checks the rest - mapped by refused()).
     *
     * @template TData
     * @param FormInterface<TData> $form
     */
    public static function validate(FormInterface $form, null|int $piecesPlaced, TranslatorInterface $translator): void
    {
        if ($piecesPlaced === null || $piecesPlaced < 1) {
            $form->get('piecesPlaced')->addError(new FormError($translator->trans('unfinished_result.form.pieces_required')));
        }
    }

    /**
     * A refusal of the unfinished result as an error on its field - false for anything else.
     *
     * @template TData
     * @param FormInterface<TData> $form
     */
    public static function refused(\Throwable $refusal, FormInterface $form, TranslatorInterface $translator): bool
    {
        if ($refusal instanceof InvalidPiecesPlaced) {
            $form->get('piecesPlaced')->addError(new FormError($refusal->allPlaced()
                ? $translator->trans('unfinished_result.form.pieces_all', ['%count%' => $refusal->puzzlePiecesCount])
                : $translator->trans('unfinished_result.form.pieces_invalid', ['%max%' => max(1, $refusal->puzzlePiecesCount - 1)])));

            return true;
        }

        if ($refusal instanceof UnfinishedTotalTimeWithinLimit) {
            $form->get('timeMinutes')->addError(new FormError($translator->trans('unfinished_result.form.total_within_limit', [
                '%minutes%' => $refusal->minutesLimit,
                '%time%' => (new SolvingTime($refusal->totalSeconds))->toTimeString() ?? '',
            ])));

            return true;
        }

        // Before its parent: the round has no time limit yet and none was typed (or not 1-600 minutes)
        if ($refusal instanceof UnfinishedResultNeedsTypedTimeLimit) {
            $form->get('timeLimitMinutes')->addError(new FormError($translator->trans('unfinished_result.form.time_limit_required', [
                '%max%' => UnfinishedResultNeedsTypedTimeLimit::MAX_MINUTES,
            ])));

            return true;
        }

        // Before its parent: the puzzle is in several rounds of the category and nothing named one of them
        if ($refusal instanceof UnfinishedResultRoundNotIdentified) {
            $form->get('unfinished')->addError(new FormError($translator->trans('shared_round.unfinished_not_identified')));

            return true;
        }

        if ($refusal instanceof UnfinishedResultNeedsTimeLimit) {
            $form->get('unfinished')->addError(new FormError($translator->trans('unfinished_result.form.needs_round')));

            return true;
        }

        return false;
    }
}
