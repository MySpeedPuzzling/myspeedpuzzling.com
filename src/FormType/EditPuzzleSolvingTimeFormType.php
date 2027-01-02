<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\FormData\EditPuzzleSolvingTimeFormData;
use SpeedPuzzling\Web\Results\BagAnswer;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Services\CompetitionChoicesBuilder;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Value\CompetitionChoices;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<EditPuzzleSolvingTimeFormData>
 */
final class EditPuzzleSolvingTimeFormType extends AbstractType
{
    public function __construct(
        readonly private BrandChoicesBuilder $brandChoicesBuilder,
        readonly private TranslatorInterface $translator,
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private CompetitionChoicesBuilder $competitionChoicesBuilder,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $brandChoices = $this->brandChoicesBuilder->build();

        // What this time is linked to (a one-time event, its series pick or an explicit edition) is always offered, even
        // when it is not publicly visible (any more) — otherwise the control renders empty and a re-save detaches the time
        /** @var null|CompetitionPick $currentCompetitionPick */
        $currentCompetitionPick = $options['current_competition_pick'] ?? null;
        /** @var null|CompetitionPick $submittedCompetitionPick */
        $submittedCompetitionPick = $options['submitted_competition_pick'] ?? null;
        $competitionChoices = $this->competitionChoicesBuilder->build($currentCompetitionPick, $submittedCompetitionPick);

        // A submit without a mode (or an empty one) keeps the mode the time has - the property is not nullable
        $data = $builder->getData();
        $storedMode = $data instanceof EditPuzzleSolvingTimeFormData ? $data->mode : PuzzleAddMode::SpeedPuzzling;

        // Mode field (hidden, controlled by JS) - only Speed and Relax modes for editing
        $builder->add('mode', EnumType::class, [
            'class' => PuzzleAddMode::class,
            'label' => false,
            // Symfony runs the filter over the choices a value is looked up for, null included (Sentry WEB-E9)
            'choice_filter' => fn (null|PuzzleAddMode $mode): bool => $mode !== null && $mode !== PuzzleAddMode::Collection,
            'empty_data' => $storedMode->value,
            'attr' => [
                'class' => 'd-none',
            ],
        ]);

        // Brand + puzzle: only whoever tracked the result may move it to another puzzle, and only to one that exists
        // (docs/features/duplicate-results.md, Layer 4). For everybody else both stay disabled - a disabled field
        // keeps the result's own puzzle whatever is submitted
        /** @var bool $canChangePuzzle */
        $canChangePuzzle = $options['can_change_puzzle'];

        $builder->add('brand', TextType::class, [
            'label' => 'forms.brand',
            'required' => true,
            'disabled' => $canChangePuzzle === false,
            'autocomplete' => true,
            'options_as_html' => true,
            'empty_data' => '',
            'tom_select_options' => [
                'create' => false,
                'persist' => false,
                'maxItems' => 1,
                'options' => $brandChoices,
                'closeAfterSelect' => true,
                'createOnBlur' => false,
                'searchField' => BrandChoicesBuilder::SEARCH_FIELDS,
            ],
            'attr' => [
                'data-fetch-url' => $this->urlGenerator->generate('puzzle_by_brand_autocomplete'),
                'data-list-nothing-found' => $this->translator->trans('nothing_here.found.title'),
            ],
        ]);

        $builder->add('competition', TextType::class, [
            'label' => 'forms.competition',
            'help' => 'forms.competition_help',
            'required' => false,
            'autocomplete' => true,
            'options_as_html' => true,
            'tom_select_options' => [
                'create' => false,
                'persist' => false,
                'maxItems' => 1,
                'options' => $competitionChoices->lazyOptions(),
                'optgroups' => $competitionChoices->lazyOptgroups(),
                'searchField' => ['text', 'keywords'],
                'closeAfterSelect' => true,
                'createOnBlur' => false,
            ],
            'attr' => [
                'data-list-nothing-found' => $this->translator->trans('nothing_here.found.title'),
            ],
        ]);

        UnfinishedResultFields::add($builder);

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

        $builder->add('puzzle', TextType::class, [
            'label' => 'forms.puzzle',
            'help' => 'edit_time_puzzle.picker_help',
            'required' => true,
            'disabled' => $canChangePuzzle === false,
            'autocomplete' => true,
            'options_as_html' => true,
            'tom_select_options' => [
                'create' => false,
                'persist' => false,
                'maxItems' => 1,
                'closeAfterSelect' => true,
                'createOnBlur' => false,
                'searchField' => PuzzleChoicesBuilder::SEARCH_FIELDS,
            ],
            'attr' => [
                'data-choose-brand-placeholder' => $this->translator->trans('forms.puzzle_choose_brand_placeholder'),
                'data-choose-puzzle-placeholder' => $this->translator->trans('forms.puzzle_choose_placeholder'),
                'data-list-failed' => $this->translator->trans('forms.puzzle_list_failed'),
                'data-list-again' => $this->translator->trans('loading_place.again'),
                'data-list-loading' => $this->translator->trans('loading_place.loading'),
                'data-list-nothing-found' => $this->translator->trans('nothing_here.found.title'),
            ],
        ]);

        // Time as separate inputs
        $builder->add('timeHours', NumberType::class, [
            'label' => 'forms.time_hours',
            'required' => false,
            'html5' => true,
            'empty_data' => '0',
            'attr' => [
                'min' => 0,
                'max' => 999,
                'class' => 'form-control text-center time-input',
                'inputmode' => 'numeric',
                'onfocus' => PuzzleAddFormType::SELECT_NUMBER_ON_FOCUS,
            ],
        ]);

        $builder->add('timeMinutes', NumberType::class, [
            'label' => 'forms.time_minutes',
            'required' => false,
            'html5' => true,
            'empty_data' => '0',
            'attr' => [
                'min' => 0,
                'max' => 59,
                'class' => 'form-control text-center time-input',
                'inputmode' => 'numeric',
                'onfocus' => PuzzleAddFormType::SELECT_NUMBER_ON_FOCUS,
            ],
        ]);

        $builder->add('timeSeconds', NumberType::class, [
            'label' => 'forms.time_seconds',
            'required' => false,
            'html5' => true,
            'empty_data' => '0',
            'attr' => [
                'min' => 0,
                'max' => 59,
                'class' => 'form-control text-center time-input',
                'inputmode' => 'numeric',
                'onfocus' => PuzzleAddFormType::SELECT_NUMBER_ON_FOCUS,
            ],
        ]);

        $builder->add('comment', TextareaType::class, [
            'label' => 'forms.comment',
            'required' => false,
        ]);

        $builder->add('finishedPuzzlesPhoto', FileType::class, [
            'label' => 'forms.finished_puzzle_photo',
            'required' => false,
            'constraints' => [
                FinishedPuzzlePhoto::constraint(),
            ],
        ]);

        $builder->add('finishedAt', DateType::class, [
            'label' => 'forms.date_finished',
            'required' => false,
            'widget' => 'single_text',
            'format' => 'dd.MM.yyyy',
            'html5' => false,
            'input' => 'datetime_immutable',
            'input_format' => 'd.m.Y',
            // Needed in Speed only: puzzle_add_form_controller.js changes the label's class with the mode
            'field_mark' => FieldMark::Changes,
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($competitionChoices): void {
            $form = $event->getForm();
            $data = $event->getData();
            assert($data instanceof EditPuzzleSolvingTimeFormData);

            $this->applyDynamicRules($form, $data, $competitionChoices);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EditPuzzleSolvingTimeFormData::class,
            // What the edited time is currently linked to (server-derived by the controller, never from the request:
            // CompetitionPick::ofTime()) — the picker always offers it, see CompetitionChoicesBuilder
            'current_competition_pick' => null,
            // What a refused submit held — an edition picked by typing or from the short list is offered again while it
            // is publicly visible
            'submitted_competition_pick' => null,
            // Only whoever tracked the result (EditTimeController)
            'can_change_puzzle' => false,
            // "What did you solve?" answered (AddFormBags), null = not asked
            'bag_answer' => null,
        ]);

        $resolver->setAllowedTypes('current_competition_pick', ['null', CompetitionPick::class]);
        $resolver->setAllowedTypes('submitted_competition_pick', ['null', CompetitionPick::class]);
        $resolver->setAllowedTypes('can_change_puzzle', 'bool');
        $resolver->setAllowedTypes('bag_answer', ['null', BagAnswer::class]);
    }

    /**
     * @param mixed[] $options
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (($options['bag_answer'] ?? null) instanceof BagAnswer) {
            PuzzleAddFormType::showWholeOfBag($view, $options['bag_answer']);
        }
    }

    /**
     * @param FormInterface<EditPuzzleSolvingTimeFormData> $form
     */
    private function applyDynamicRules(
        FormInterface $form,
        EditPuzzleSolvingTimeFormData $data,
        CompetitionChoices $competitionChoices,
    ): void {
        // Time is required only for Speed Puzzling mode - except for a result that did not finish within the time limit,
        // whose time is the optional total (docs/features/competitions-management/unfinished-results-plan.md)
        if ($data->mode === PuzzleAddMode::SpeedPuzzling && $data->hasTime() === false && $data->isUnfinished() === false) {
            $form->get('timeMinutes')->addError(new FormError($this->translator->trans('forms.time_required')));
        }

        if ($data->isUnfinished()) {
            UnfinishedResultFields::validate($form, $data->piecesPlacedCount(), $this->translator);
        }

        // Existing puzzles only - no new puzzle from the edit form (EditTimeController checks that it exists)
        if ($data->puzzle === null || Uuid::isValid($data->puzzle) === false) {
            $form->get('puzzle')->addError(new FormError($this->translator->trans('edit_time_puzzle.choose_from_list')));
        }

        // Competition: an offered one-time event or series, the current link, or a publicly visible edition (typed or
        // picked from the short list) - never echoes a name
        if ($data->competition !== null && trim($data->competition) !== '') {
            $competitionPick = CompetitionPick::tryFrom($data->competition);

            if ($competitionPick === null || $competitionChoices->accepts($competitionPick) === false) {
                $form->get('competition')->addError(new FormError($this->translator->trans('forms.competition_not_selectable')));
            }
        }
    }
}
