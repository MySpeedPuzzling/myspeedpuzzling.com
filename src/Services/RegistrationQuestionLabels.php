<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Results\RegistrationQuestionField;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words of an organiser's own question: theirs as they wrote them, else those of a ready-made one in the reader's language
 */
readonly final class RegistrationQuestionLabels
{
    public function __construct(
        private TranslatorInterface $translator,
        private RoundNames $roundNames,
    ) {
    }

    public function of(RegistrationQuestionAsked $asked): string
    {
        $question = $asked->question;

        if ($question->label !== null) {
            return $question->label;
        }

        if ($question->kind === RegistrationQuestionKind::PairOrTeam) {
            $round = $asked->rounds[0] ?? null;

            return $this->translator->trans('registration_question.' . ($round?->category === RoundCategory::Duo ? 'pair' : 'team') . '.heading', [
                '%round%' => $round !== null ? $this->roundNames->shown($round->name, $round->generatedName) : '',
            ]);
        }

        return $question->preset !== null ? $this->translator->trans('registration_question.preset.' . $question->preset->value) : '';
    }

    /**
     * @return array<string, string> the field of a form => its words, for the list of mistakes
     */
    public function ofForm(null|RegistrationQuestionForm $form): array
    {
        $fields = $form->fields ?? [];

        return array_combine(
            array_map(static fn (RegistrationQuestionField $field): string => $field->id(), $fields),
            array_map(fn (RegistrationQuestionField $field): string => $this->of($field->asked), $fields),
        );
    }
}
