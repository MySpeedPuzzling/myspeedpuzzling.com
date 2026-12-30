<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A question the organiser writes (docs/features/competitions-management/registration.md "Own questions"). Its rules are
 * RegistrationQuestionDraft::problems(), here only what is said beside a field before that.
 */
final class RegistrationQuestionFormData
{
    /** What the page can write so far */
    public const array KINDS = [RegistrationQuestionKind::ShortText, RegistrationQuestionKind::LongText];

    #[Assert\NotBlank(message: 'registration_question_label_missing', normalizer: 'trim')]
    #[Assert\Length(max: RegistrationQuestion::LABEL_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $label = null;

    #[Assert\Length(max: RegistrationQuestion::HELP_MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $help = null;

    #[Assert\NotNull(message: 'registration_question_kind_missing')]
    public null|RegistrationQuestionKind $kind = RegistrationQuestionKind::ShortText;

    public bool $onlyChosenRounds = false;

    /** @var array<string> */
    public array $roundIds = [];

    public bool $isRequired = false;

    public bool $mayStayOpen = true;

    /** Said together with a missing question, not only after the next save */
    #[Assert\Callback]
    public function checkRounds(ExecutionContextInterface $context): void
    {
        if ($this->onlyChosenRounds && $this->roundIds === []) {
            $context->buildViolation('registration_question_no_round')->atPath('roundIds')->addViolation();
        }
    }

    public static function fromQuestion(RegistrationQuestion $question): self
    {
        $data = new self();
        $data->label = $question->label;
        $data->help = $question->help;
        $data->kind = $question->kind;
        $data->onlyChosenRounds = $question->onlyChosenRounds;
        $data->roundIds = $question->roundIds;
        $data->isRequired = $question->isRequired;
        $data->mayStayOpen = $question->mayStayOpen;

        return $data;
    }

    public function draft(): RegistrationQuestionDraft
    {
        return new RegistrationQuestionDraft(
            label: $this->label,
            help: $this->help,
            isRequired: $this->isRequired,
            onlyChosenRounds: $this->onlyChosenRounds,
            // Ticked, and then "Everybody" after all
            roundIds: $this->onlyChosenRounds ? array_values($this->roundIds) : [],
            mayStayOpen: $this->mayStayOpen,
        );
    }
}
