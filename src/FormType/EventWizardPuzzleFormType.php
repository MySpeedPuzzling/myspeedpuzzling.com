<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormData\CompetitionRoundFormData;
use SpeedPuzzling\Web\FormData\EventWizardPuzzleFormData;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The event creation wizard's "Puzzle & format" (W-creation-wizard-research.md §3.4). The puzzle fields are the round
 * puzzle form's own (RoundPuzzleFormType - brand + puzzle autocomplete, a new puzzle's pieces, photo and codes, "keep it
 * secret" + what to hide), the puzzle optional ("Decide later").
 *
 * Options:
 * - `stopwatch_reveal`: "when I start the stopwatch" among the reveal choices (COMPETITION_TOOLKIT_MANAGE);
 * - `puzzle_format`: "each competitor solves all / K of them" (COMPETITION_TOOLKIT_MANAGE, or a round using `pick`
 *   already - the edit round form's rule), shown by the template once the round has a puzzle and another is added.
 *
 * @extends AbstractType<EventWizardPuzzleFormData>
 */
final class EventWizardPuzzleFormType extends AbstractType
{
    public function __construct(
        private readonly RoundPuzzleFormType $roundPuzzleFormType,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'label' => 'event_wizard.puzzle.who_competes',
            'choice_label' => static fn (RoundCategory $category): string => match ($category) {
                RoundCategory::Solo => 'competition.round.category.solo',
                RoundCategory::Duo => 'event_wizard.puzzle.category_pairs',
                RoundCategory::Team => 'event_wizard.puzzle.category_teams',
            },
            'expanded' => true,
        ]);

        $builder->add('teamSize', IntegerType::class, [
            'label' => 'event_wizard.puzzle.team_size',
            'help' => 'participants_sheet_server.round_form.team_size_help',
            'required' => false,
            'attr' => [
                'min' => CompetitionRound::TEAM_SIZE_MIN,
                'max' => CompetitionRound::TEAM_SIZE_MAX,
                'step' => 1,
                'inputmode' => 'numeric',
                'class' => 'w-auto',
            ],
        ]);

        // Empty = the generated name, which follows who competes
        $builder->add('roundName', TextType::class, [
            'label' => 'event_wizard.puzzle.round_name',
            'help' => 'event_wizard.puzzle.round_name_help',
            'required' => false,
            'attr' => ['maxlength' => 250, 'autocomplete' => 'off'],
        ]);

        // A page opened before the name was asked here: the round keeps its name
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $submitted = $event->getData();

            if (is_array($submitted) && array_key_exists('roundName', $submitted) === false) {
                $submitted['roundName'] = $event->getForm()->get('roundName')->getData();
                $event->setData($submitted);
            }
        });

        $builder->add('minutesLimit', IntegerType::class, [
            'label' => 'competition.round.form.minutes_limit',
            'attr' => ['min' => 1, 'step' => 1, 'inputmode' => 'numeric', 'class' => 'w-auto'],
        ]);

        /** @var string $competitionId */
        $competitionId = $options['competition_id'];
        // The round puzzle form's fields, built into this form - its data class has the same properties
        /** @phpstan-ignore argument.type */
        $this->roundPuzzleFormType->buildForm($builder, [
            'competition_id' => $competitionId,
            'puzzle_required' => false,
        ]);

        $revealChoices = [RoundPuzzleReveal::Automatic];
        if ($options['stopwatch_reveal'] === true) {
            $revealChoices[] = RoundPuzzleReveal::Stopwatch;
        }
        $revealChoices[] = RoundPuzzleReveal::Manual;

        // Labels in templates/event_wizard/puzzle.html.twig (the automatic one names its moment)
        $builder->add('revealMode', EnumType::class, [
            'class' => RoundPuzzleReveal::class,
            'choices' => $revealChoices,
            'label' => 'event_wizard.puzzle.reveal_label',
            'choice_label' => static fn (RoundPuzzleReveal $reveal): string => 'event_wizard.puzzle.reveal_' . $reveal->value,
            'expanded' => true,
        ]);

        if ($options['stopwatch_reveal'] === true) {
            // Rendered under the "when I start the stopwatch" choice - optional, 0 = right at the start
            $builder->add('stopwatchRevealDelayMinutes', IntegerType::class, [
                'label' => 'event_wizard.puzzle.stopwatch_reveal_delay',
                'help' => 'event_wizard.puzzle.stopwatch_reveal_delay_help',
                'help_translation_parameters' => ['%max%' => RoundPuzzleReveal::MAX_DELAY_MINUTES],
                'required' => false,
                'invalid_message' => 'competition_round_reveal_delay_range',
                'invalid_message_parameters' => ['{{ min }}' => '0', '{{ max }}' => (string) RoundPuzzleReveal::MAX_DELAY_MINUTES],
                'attr' => [
                    'min' => 0,
                    'max' => RoundPuzzleReveal::MAX_DELAY_MINUTES,
                    'step' => 1,
                    'inputmode' => 'numeric',
                    'placeholder' => '0',
                    'class' => 'w-auto',
                ],
            ]);
        }

        // "Add another puzzle": saved, then this step again; "Finish later": saved, then the draft's page
        $builder->add('another', SubmitType::class, [
            'label' => 'event_wizard.puzzle.add_another',
        ]);
        $builder->add('later', SubmitType::class, [
            'label' => 'event_wizard.finish_later',
        ]);

        if ($options['puzzle_format'] === true) {
            /** @var int $puzzlesCount */
            $puzzlesCount = $options['puzzles_count'];

            // The round edit form's three choices and words (CompetitionRoundFormType, reliability hardening T1)
            $builder->add('puzzleFormat', ChoiceType::class, [
                'property_path' => 'puzzleFormatChoice',
                'label' => 'competition_toolkit.round_format.form.label',
                'choices' => [
                    'competition_toolkit.round_format.name.total' => CompetitionRoundFormData::FORMAT_CHOICE_TOTAL,
                    'competition_toolkit.round_format.name.choice_all' => CompetitionRoundFormData::FORMAT_CHOICE_ALL,
                    'competition_toolkit.round_format.name.choice_pick' => CompetitionRoundFormData::FORMAT_CHOICE_PICK,
                ],
                'choice_translation_parameters' => static fn (): array => ['%count%' => $puzzlesCount],
                'expanded' => true,
            ]);

            $builder->add('puzzlesToSolve', IntegerType::class, [
                'label' => 'competition_toolkit.round_format.name.to_solve',
                'help' => 'competition_toolkit.round_format.name.to_solve_help',
                'help_translation_parameters' => ['%count%' => $puzzlesCount],
                'required' => false,
                'attr' => ['min' => 1, 'step' => 1, 'inputmode' => 'numeric', 'class' => 'w-auto'],
            ]);
        }
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // "Leave the puzzle empty and continue" stands above them already
        $view['brand']->vars['field_mark'] = FieldMark::None->value;
        $view['puzzle']->vars['field_mark'] = FieldMark::None->value;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardPuzzleFormData::class,
            'stopwatch_reveal' => false,
            'puzzle_format' => false,
            // The round's puzzles now - "Solve all N" names N
            'puzzles_count' => 0,
        ]);

        $resolver->setRequired('competition_id');
        $resolver->setAllowedTypes('competition_id', 'string');
        $resolver->setAllowedTypes('stopwatch_reveal', 'bool');
        $resolver->setAllowedTypes('puzzle_format', 'bool');
        $resolver->setAllowedTypes('puzzles_count', 'int');
    }
}
