<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\FormData\PuzzleAddFormData;
use SpeedPuzzling\Web\FormData\PuzzleNameFormData;
use SpeedPuzzling\Web\Results\BagAnswer;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Services\CompetitionChoicesBuilder;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\CompetitionChoices;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use SpeedPuzzling\Web\Value\LazyJsonValue;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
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
 * @extends AbstractType<PuzzleAddFormData>
 */
final class PuzzleAddFormType extends AbstractType
{
    /**
     * Hours, minutes and seconds, here and in EditPuzzleSolvingTimeFormType: the number is selected a moment after the
     * field gets the cursor, so that typing replaces it. Not any more once something is typed or the field is left:
     * selecting would mark the first digit for the second to replace, and move the cursor back (TimeFieldsScriptTest).
     */
    public const string SELECT_NUMBER_ON_FOCUS = <<<'JS'
        const timer = setTimeout(() => this.select(), 100);
        ['input', 'blur'].forEach((type) => this.addEventListener(type, () => clearTimeout(timer), { once: true }))
        JS;

    public function __construct(
        readonly private BrandChoicesBuilder $brandChoicesBuilder,
        readonly private TranslatorInterface $translator,
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private CompetitionChoicesBuilder $competitionChoicesBuilder,
        // Kill switch ADD_FORM_LISTS_AFTER_PAGE (docs/features/feature_flags.md): off = both whole lists in the page again
        #[Autowire(param: 'addFormListsAfterPage')]
        readonly private bool $listsAfterPage = true,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $formData = $builder->getData();
        assert($formData instanceof PuzzleAddFormData);

        // A deep link's pick (`?competition=` / `?series=`) is always offered; a refused submit's edition again while public
        /** @var null|CompetitionPick $currentCompetitionPick */
        $currentCompetitionPick = $options['current_competition_pick'] ?? null;
        /** @var null|CompetitionPick $submittedCompetitionPick */
        $submittedCompetitionPick = $options['submitted_competition_pick'] ?? null;
        $competitionChoices = $this->competitionChoicesBuilder->build($currentCompetitionPick, $submittedCompetitionPick);

        // Mode field (hidden, controlled by JS)
        $builder->add('mode', EnumType::class, [
            'class' => PuzzleAddMode::class,
            'label' => false,
            'attr' => [
                'class' => 'd-none',
            ],
        ]);

        // Puzzle selection fields (all modes)
        $builder->add('brand', TextType::class, [
            'label' => 'forms.brand',
            // Out of sight, for screen readers: everybody else reads it in the open list (`data-list-help`)
            'help' => 'forms.brand_list_help',
            'help_attr' => ['class' => 'visually-hidden'],
            'required' => true,
            'autocomplete' => true,
            'empty_data' => '',
            'options_as_html' => true,
            'tom_select_options' => [
                'create' => true,
                'persist' => false,
                'maxItems' => 1,
                // Only the brand the form opens with (a puzzle given, a refused submit), worked out while rendering - the
                // whole list (~2,300 brands, ~0.9 MB of option HTML) is fetched after the page has drawn from
                // `data-brand-options-url` (time_form_autocomplete_controller.js, AddFormBrandsController)
                'options' => $this->listsAfterPage
                    ? new LazyJsonValue(fn (): array => $this->brandChoicesBuilder->selected($formData->brand))
                    : $this->brandChoicesBuilder->build(),
                'closeAfterSelect' => true,
                'createOnBlur' => true,
                'searchField' => BrandChoicesBuilder::SEARCH_FIELDS,
            ],
            'attr' => [
                'data-fetch-url' => $this->urlGenerator->generate('puzzle_by_brand_autocomplete'),
                'data-list-help' => $this->translator->trans('forms.brand_list_help'),
                // A typed brand that is there in another spelling is that one (assets/same_brand_name.js). The organisers' forms only find it
                'data-takes-same-brand' => 'true',
            ] + ($this->listsAfterPage ? [
                'data-brand-options-url' => $this->urlGenerator->generate('add_form_brands'),
                // A brand the browser restored into the field is shown with this while the list cannot be had
                'data-chosen-brand-label' => $this->translator->trans('forms.chosen_brand'),
                // A brand typed before the list arrived and kept as typed: "Did you mean Ravensburger?" (one tap)
                'data-brand-suggestion-text' => $this->translator->trans('forms.brand_did_you_mean'),
                'data-brand-keep-text' => $this->translator->trans('forms.brand_keep_typed'),
                // The suggested brand's button, for screen readers ("Use brand Ravensburger")
                'data-brand-use-text' => $this->translator->trans('forms.brand_use_suggested'),
            ] : []),
        ]);

        $builder->add('puzzle', TextType::class, [
            'label' => 'forms.puzzle',
            'help' => 'forms.puzzle_list_help',
            'help_attr' => ['class' => 'visually-hidden'],
            'required' => true,
            'autocomplete' => true,
            'options_as_html' => true,
            'tom_select_options' => [
                'create' => true,
                'persist' => false,
                'maxItems' => 1,
                'closeAfterSelect' => true,
                'createOnBlur' => true,
                'searchField' => PuzzleChoicesBuilder::SEARCH_FIELDS,
            ],
            'attr' => [
                'data-choose-brand-placeholder' => $this->translator->trans('forms.puzzle_choose_brand_placeholder'),
                'data-choose-puzzle-placeholder' => $this->translator->trans('forms.puzzle_choose_placeholder'),
                'data-list-failed' => $this->translator->trans('forms.puzzle_list_failed'),
                'data-list-again' => $this->translator->trans('loading_place.again'),
                'data-list-loading' => $this->translator->trans('loading_place.loading'),
                'data-list-help' => $this->translator->trans('forms.puzzle_list_help'),
            ],
        ]);

        // New puzzle fields
        $builder->add('puzzlePiecesCount', NumberType::class, [
            'label' => 'forms.pieces_count',
            'label_attr' => ['class' => 'required'],
            'required' => false,
            'field_mark' => FieldMark::Needed,
        ]);

        $builder->add('puzzlePhoto', FileType::class, [
            'label' => 'forms.puzzle_box_photo',
            'required' => false,
            'label_attr' => ['class' => 'required'],
            'field_mark' => FieldMark::Needed,
            'constraints' => [
                PuzzleBoxPhoto::constraint(),
            ],
        ]);

        // One input each on this form (a box carries one barcode and one brand code - other editions' codes come through
        // suggestions); still code lists, so a form rendered before shows and keeps every code it posted
        $builder->add('puzzleEans', CodeListType::class, [
            'numeric' => true,
        ]);

        $builder->add('puzzleBrandCodes', CodeListType::class);

        // The language of a new puzzle's name, behind "No English title on the box?" - empty = English or not known
        $builder->add('nameLanguage', PuzzleNameLanguageType::class, [
            'placeholder' => 'puzzle_names.main_title_language_not_set',
            'english' => false,
        ]);

        // Names of other boxes of a new puzzle, behind "+ name in another language" on the puzzle's label line
        $builder->add('alternativeNames', CollectionType::class, [
            'label' => false,
            'required' => false,
            'entry_type' => PuzzleNameType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => static fn (null|PuzzleNameFormData $row): bool => $row === null || trim($row->name ?? '') === '',
            'prototype_data' => new PuzzleNameFormData(language: PuzzleNameLanguageChoices::forNewName($this->translator->getLocale())),
            'error_bubbling' => false,
        ]);

        // Speed puzzling specific fields - time as separate inputs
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
                'onfocus' => self::SELECT_NUMBER_ON_FOCUS,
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
                'onfocus' => self::SELECT_NUMBER_ON_FOCUS,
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
                'onfocus' => self::SELECT_NUMBER_ON_FOCUS,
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
                // Only the option the form opens with (a deep link's pick, a refused submit's choice), worked out while
                // rendering - no list statement for an empty field. The whole list is fetched after the page has drawn
                // from `data-competition-options-url` (competition_picker_controller.js, AddFormCompetitionsController)
                'options' => $this->listsAfterPage
                    ? $competitionChoices->lazySelectedOptions(static fn (): null|string => $formData->competition)
                    : $competitionChoices->lazyOptions(),
                'optgroups' => $this->listsAfterPage
                    ? $competitionChoices->lazySelectedOptgroups(static fn (): null|string => $formData->competition)
                    : $competitionChoices->lazyOptgroups(),
                'searchField' => ['text', 'keywords'],
                'closeAfterSelect' => true,
                'createOnBlur' => false,
            ],
            'attr' => [
                'data-list-nothing-found' => $this->translator->trans('nothing_here.found.title'),
                ...($this->listsAfterPage ? ['data-competition-options-url' => $this->urlGenerator->generate('add_form_competitions')] : []),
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

        // Common fields (Speed & Relax)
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

        // Collection specific fields
        /** @var array<string, string> $collections */
        $collections = $options['collections'] ?? [];

        /** @var bool $hasActiveMembership */
        $hasActiveMembership = $options['has_active_membership'] ?? true;

        /** @var array<string, array{icon: string, color: string}> $looks */
        $looks = $options['collection_looks'];
        $collectionChoices = [];
        foreach ($collections as $name => $collectionId) {
            // The collection's look in the picker (assets/tom_select_default_option.js)
            $collectionChoices[] = [
                'value' => $collectionId,
                'text' => $name,
                ...($looks[$collectionId] ?? []),
            ];
        }

        // Non-members cannot create new collections
        $allowCreateCollection = $hasActiveMembership;

        $builder->add('collection', TextType::class, [
            'label' => 'forms.add_puzzle_to_collection.collection',
            'help' => 'forms.add_puzzle_to_collection.collection_help',
            'required' => false,
            'field_mark' => FieldMark::Needed,
            'autocomplete' => true,
            'tom_select_options' => [
                'create' => $allowCreateCollection,
                'persist' => false,
                'maxItems' => 1,
                'options' => $collectionChoices,
                'closeAfterSelect' => true,
                'createOnBlur' => $allowCreateCollection,
            ],
            'attr' => [
                'class' => 'form-control',
                'maxlength' => 100,
                'data-create-label' => $this->translator->trans('forms.add_puzzle_to_collection.create_new'),
            ],
        ]);

        $builder->add('collectionDescription', TextareaType::class, [
            'label' => 'collections.form.description',
            'required' => false,
            'help' => 'forms.max_characters',
            'attr' => [
                'class' => 'form-control',
                'rows' => 2,
            ],
        ]);

        $builder->add('collectionVisibility', EnumType::class, [
            'class' => CollectionVisibility::class,
            'choices' => CollectionVisibility::choices(),
            'label' => 'collections.form.who_sees',
            'required' => false,
            // No empty line before the answers. "Only me" is chosen beforehand and saved when nothing is sent: never "optional"
            'placeholder' => false,
            'empty_data' => CollectionVisibility::Private->value,
            'field_mark' => FieldMark::None,
            'choice_label' => static fn (CollectionVisibility $visibility): string => $visibility->translationKey(),
        ]);

        $builder->add('collectionComment', TextareaType::class, [
            'label' => 'forms.add_puzzle_to_collection.comment',
            'required' => false,
            'help' => 'forms.max_characters',
            'attr' => [
                'rows' => 3,
                'maxlength' => 500,
                'placeholder' => 'forms.add_puzzle_to_collection.comment_placeholder',
            ],
        ]);

        /** @var bool $unfinishedEnabled */
        $unfinishedEnabled = $options['unfinished_enabled'] ?? true;
        /** @var bool $onlyForMe */
        $onlyForMe = $options['only_for_me'] ?? false;
        $isNewBag = ($options['bag_answer'] ?? null) instanceof BagAnswer && $options['bag_answer']->newBag !== null;

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($competitionChoices, $unfinishedEnabled, $hasActiveMembership, $onlyForMe, $isNewBag): void {
            $form = $event->getForm();
            $data = $event->getData();
            assert($data instanceof PuzzleAddFormData);

            // The kill switch UNFINISHED_RESULTS_FORM off: a switch posted by a page rendered before means nothing - before
            // the rules, so "time required" applies as to any finished result (docs/features/feature_flags.md)
            if ($unfinishedEnabled === false) {
                $data->unfinished = false;
            }

            $this->applyDynamicRules($form, $data, $competitionChoices, $hasActiveMembership, $onlyForMe, $isNewBag);
        });
    }

    /**
     * @param mixed[] $options
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if (($options['bag_answer'] ?? null) instanceof BagAnswer) {
            self::showWholeOfBag($view, $options['bag_answer']);
        }
    }

    /**
     * A refused save of a bag (AddFormBags): the form is still about the puzzle the question was asked for, and the fields of
     * a new puzzle stay empty
     */
    public static function showWholeOfBag(FormView $view, BagAnswer $answer): void
    {
        $view->children['puzzle']->vars['value'] = $answer->whole->puzzleId;
        $view->children['brand']->vars['value'] = $answer->whole->manufacturerId;

        foreach (['puzzlePiecesCount', 'nameLanguage'] as $field) {
            if (isset($view->children[$field])) {
                $view->children[$field]->vars['value'] = '';
            }
        }

        foreach ($view->children['puzzleEans']->children ?? [] as $code) {
            $code->vars['value'] = '';
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            // CollectionLook::pickerLooks()
            'collection_looks' => [],
            'data_class' => PuzzleAddFormData::class,
            'collections' => [],
            'has_active_membership' => true,
            // The deep link's pick (`?competition=` / `?series=`, PuzzleAddController) — always offered by the picker
            'current_competition_pick' => null,
            // What a refused submit held (PuzzleAddController reads it before the form is built) — an edition picked by
            // typing or from the short list is offered again while it is publicly visible
            'submitted_competition_pick' => null,
            // "I didn't finish within the time limit" (UNFINISHED_RESULTS_FORM) - off: a posted switch is ignored
            'unfinished_enabled' => true,
            // "Who can see this puzzle?" answered with "Only me" (AddFormWhoSees): a new puzzle needs neither its
            // pieces nor a photo
            'only_for_me' => false,
            // "What did you solve?" answered (AddFormBags), null = not asked
            'bag_answer' => null,
        ]);

        $resolver->setAllowedTypes('collections', 'array');
        $resolver->setAllowedTypes('collection_looks', 'array');
        $resolver->setAllowedTypes('has_active_membership', 'bool');
        $resolver->setAllowedTypes('current_competition_pick', ['null', CompetitionPick::class]);
        $resolver->setAllowedTypes('submitted_competition_pick', ['null', CompetitionPick::class]);
        $resolver->setAllowedTypes('unfinished_enabled', 'bool');
        $resolver->setAllowedTypes('only_for_me', 'bool');
        $resolver->setAllowedTypes('bag_answer', ['null', BagAnswer::class]);
    }

    /**
     * @param FormInterface<PuzzleAddFormData> $form
     */
    private function applyDynamicRules(
        FormInterface $form,
        PuzzleAddFormData $data,
        CompetitionChoices $competitionChoices,
        bool $hasActiveMembership,
        bool $onlyForMe,
        bool $isNewBag,
    ): void {
        $mode = $data->mode;

        // Puzzle is required in all modes - either an existing puzzle (UUID) or a new puzzle name.
        // The field can be missing from the request entirely (e.g. disabled input on the client),
        // so this must be validated server-side to avoid dispatching a message with null puzzle.
        $puzzleIsBlank = $data->puzzle === null || trim($data->puzzle) === '';
        if ($puzzleIsBlank) {
            $form->get('puzzle')->addError(new FormError($this->translator->trans('forms.required_field')));
        }

        // New puzzle validation (all modes) - skipped for blank puzzle so the required
        // error above is not drowned in pieces-count/photo errors for a puzzle never entered
        if ($puzzleIsBlank === false && Uuid::isValid($data->puzzle) === false) {
            // The browser asks for the brand before the form is sent; sent past it, the puzzle would get a brand without a name
            if ($data->brand === null || trim($data->brand) === '') {
                $form->get('brand')->addError(new FormError($this->translator->trans('forms.required_field')));
            }

            // Nobody has to count the pieces of a puzzle only the player sees, nor show a picture of it (AddFormWhoSees)
            if ($onlyForMe === false && $data->puzzlePiecesCount === null) {
                $form->get('puzzlePiecesCount')->addError(new FormError($this->translator->trans('forms.pieces_required')));
            }

            // Collection: only puzzlePhoto required (no fallback to finishedPuzzlesPhoto)
            // Speed/Relax: puzzlePhoto OR finishedPuzzlesPhoto
            if ($mode === PuzzleAddMode::Collection) {
                if ($onlyForMe === false && $data->puzzlePhoto === null) {
                    $form->get('puzzlePhoto')->addError(new FormError($this->translator->trans('forms.puzzle_photo_is_required')));
                }
            } else {
                if ($onlyForMe === false && $data->puzzlePhoto === null && $data->finishedPuzzlesPhoto === null) {
                    // A bag has no photo field of its own: the one of the finished puzzle is its picture
                    $isNewBag
                        ? $form->get('finishedPuzzlesPhoto')->addError(new FormError($this->translator->trans('puzzle_box.bags.photo_missing')))
                        : $form->get('puzzlePhoto')->addError(new FormError($this->translator->trans('forms.puzzle_photo_is_required')));
                }
            }
        }

        // Speed Puzzling: time required - except for a result that did not finish within the time limit, whose time is
        // the optional total (docs/features/competitions-management/unfinished-results-plan.md)
        if ($mode === PuzzleAddMode::SpeedPuzzling && $data->hasTime() === false && $data->isUnfinished() === false) {
            $form->get('timeMinutes')->addError(new FormError($this->translator->trans('forms.time_required')));
        }

        if ($data->isUnfinished()) {
            UnfinishedResultFields::validate($form, $data->piecesPlacedCount(), $this->translator);
        }

        // Without a membership puzzles go to the main collection only. Another one is sent by a page opened before the
        // membership ended; the form comes back with everything filled in and the main collection in its place
        if ($mode === PuzzleAddMode::Collection && $hasActiveMembership === false && $data->collection !== Collection::SYSTEM_ID) {
            $form->get('collection')->addError(new FormError($this->translator->trans('collections.membership_required.only_main', [
                '%collection%' => $this->translator->trans('collections.system_name'),
            ])));
        } elseif ($mode === PuzzleAddMode::Collection && empty($data->collection)) {
            // Collection: collection required
            $form->get('collection')->addError(new FormError($this->translator->trans('forms.required_field')));
        }

        // Competition: a one-time event or series the picker offered, or a publicly visible edition (typed or picked from
        // the short list) - TomSelect can't create, but the value is user-controlled. The error never echoes a name
        if ($data->competition !== null && trim($data->competition) !== '') {
            $competitionPick = CompetitionPick::tryFrom($data->competition);

            if ($competitionPick === null || $competitionChoices->accepts($competitionPick) === false) {
                $form->get('competition')->addError(new FormError($this->translator->trans('forms.competition_not_selectable')));
            }
        }
    }
}
