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

    /** @param null|string $locale null = the language of the page */
    public function of(RegistrationQuestionAsked $asked, null|string $locale = null): string
    {
        $question = $asked->question;

        if ($question->label !== null) {
            return $question->label;
        }

        if ($question->kind === RegistrationQuestionKind::PairOrTeam) {
            return $this->translator->trans('registration_question.' . (($asked->rounds[0] ?? null)?->category === RoundCategory::Duo ? 'pair' : 'team') . '.heading', [
                '%round%' => $this->roundOf($asked, $locale),
            ], locale: $locale);
        }

        return $question->preset !== null ? $this->translator->trans('registration_question.preset.' . $question->preset->value, locale: $locale) : '';
    }

    /** The participants sheet and its export: "Your pair" speaks to the person, the organiser reads what they want */
    public function forOrganisers(RegistrationQuestionAsked $asked): string
    {
        $question = $asked->question;

        if ($question->label !== null || $question->kind !== RegistrationQuestionKind::PairOrTeam) {
            return $this->of($asked);
        }

        return $this->translator->trans('registration_question.sheet.' . ($question->asksPeople ? 'wants_to_puzzle_with' : 'pair_or_team'), [
            '%round%' => $this->roundOf($asked),
        ]);
    }

    /** In a list of what is missing: "Partner for “Pairs”" */
    public function inAList(RegistrationQuestionAsked $asked): string
    {
        $question = $asked->question;

        if ($question->label !== null || $question->kind !== RegistrationQuestionKind::PairOrTeam || $question->asksPeople === false) {
            return $this->forOrganisers($asked);
        }

        return $this->translator->trans('registration_question.reminder.' . (($asked->rounds[0] ?? null)?->category === RoundCategory::Duo ? 'partner_for' : 'teammates_for'), [
            '%round%' => $this->roundOf($asked),
        ]);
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

    private function roundOf(RegistrationQuestionAsked $asked, null|string $locale = null): string
    {
        $round = $asked->rounds[0] ?? null;

        return $round !== null ? $this->roundNames->shown($round->name, $round->generatedName, $locale) : '';
    }
}
