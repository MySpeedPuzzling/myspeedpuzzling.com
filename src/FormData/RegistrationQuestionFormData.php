<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A question the organiser writes (docs/features/competitions-management/registration.md "Own questions"). Its rules are
 * RegistrationQuestionDraft::problems(), here only what is said beside a field before that.
 */
final class RegistrationQuestionFormData
{
    /** What the page writes, in the order it offers them - a pair or team has a page of its own (PairOrTeamQuestionFormData) */
    public const array KINDS = [
        RegistrationQuestionKind::OneOfList, RegistrationQuestionKind::SeveralOfList, RegistrationQuestionKind::YesNo,
        RegistrationQuestionKind::ShortText, RegistrationQuestionKind::LongText, RegistrationQuestionKind::Number,
        RegistrationQuestionKind::People,
    ];

    /** Lines of a list nobody wrote yet */
    private const int EMPTY_LINES = 3;

    /** Null = a ready-made question of this kind asks in the reader's language */
    public null|RegistrationQuestionPreset $preset = null;

    #[Assert\Length(max: RegistrationQuestion::LABEL_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $label = null;

    #[Assert\Length(max: RegistrationQuestion::HELP_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $help = null;

    #[Assert\NotNull(message: 'registration_question_kind_missing')]
    public null|RegistrationQuestionKind $kind = RegistrationQuestionKind::ShortText;

    /** @var array<RegistrationQuestionOptionFormData> in their order on the page */
    public array $options = [];

    public null|int $maxNumber = null;

    /** How many others can be named */
    public null|int $maxPeople = 1;

    public bool $onlyChosenRounds = false;

    /** @var array<string> */
    public array $roundIds = [];

    public bool $isRequired = false;

    public bool $mayStayOpen = true;

    #[Assert\Callback]
    public function checkLabel(ExecutionContextInterface $context): void
    {
        if ($this->preset === null && trim((string) $this->label) === '') {
            $context->buildViolation('registration_question_label_missing')->atPath('label')->addViolation();
        }
    }

    /** Said together with a missing question, not only after the next save */
    #[Assert\Callback]
    public function checkRounds(ExecutionContextInterface $context): void
    {
        if ($this->onlyChosenRounds && $this->roundIds === []) {
            $context->buildViolation('registration_question_no_round')->atPath('roundIds')->addViolation();
        }
    }

    /** @param list<string> $labels */
    public static function start(RegistrationQuestionKind $kind, array $labels = [], null|RegistrationQuestionPreset $preset = null): self
    {
        $data = new self();
        $data->kind = $kind;
        $data->preset = $preset;
        $data->options = array_map(static fn (string $label): RegistrationQuestionOptionFormData => RegistrationQuestionOptionFormData::of(null, $label), $labels !== [] ? $labels : array_fill(0, self::EMPTY_LINES, ''));
        // Whoever orders shirts needs everybody's size
        $data->isRequired = $preset !== null;

        return $data;
    }

    public static function fromQuestion(RegistrationQuestion $question): self
    {
        $data = new self();
        $data->label = $question->label;
        $data->preset = $question->label === null ? $question->preset : null;
        $data->options = array_map(static fn (RegistrationQuestionOption $option): RegistrationQuestionOptionFormData => RegistrationQuestionOptionFormData::of($option->id, $option->label), $question->offeredOptions());
        $data->maxNumber = $question->maxNumber;
        $data->maxPeople = $question->kind === RegistrationQuestionKind::People ? $question->maxPeople : 1;
        $data->help = $question->help;
        $data->kind = $question->kind;
        $data->onlyChosenRounds = $question->onlyChosenRounds;
        $data->roundIds = $question->roundIds;
        $data->isRequired = $question->isRequired;
        $data->mayStayOpen = $question->mayStayOpen;

        return $data;
    }

    /**
     * What is wrong with the list or the highest number, to be said together with the other fields' mistakes
     *
     * @return list<RegistrationQuestionProblem>
     */
    public function problemsOfTheKind(): array
    {
        return $this->kind === null ? [] : array_values(array_filter(
            $this->draft()->problems($this->kind, $this->preset, []),
            static fn (RegistrationQuestionProblem $problem): bool => $problem->isOfTheKind(),
        ));
    }

    public function draft(): RegistrationQuestionDraft
    {
        return new RegistrationQuestionDraft(
            label: $this->label,
            help: $this->help,
            isRequired: $this->isRequired,
            options: array_map(static fn (RegistrationQuestionOptionFormData $option) => $option->draft(), array_values($this->options)),
            onlyChosenRounds: $this->onlyChosenRounds,
            // Ticked, and then "Everybody" after all
            roundIds: $this->onlyChosenRounds ? array_values($this->roundIds) : [],
            mayStayOpen: $this->mayStayOpen,
            maxNumber: $this->maxNumber,
            // Left empty is no number either
            maxPeople: $this->maxPeople ?? 0,
        );
    }
}
