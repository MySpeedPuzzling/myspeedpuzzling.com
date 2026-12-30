<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the organiser wrote and chose for a question of their own, tidied: single spaces, empty options left out, nothing the
 * kind does not have. problems() says everything that is wrong at once.
 */
readonly final class RegistrationQuestionDraft
{
    public null|string $label;
    public null|string $help;
    /** @var list<RegistrationQuestionOptionDraft> those offered from now on, in their order */
    public array $options;
    /** @var list<string> */
    public array $roundIds;

    /**
     * @param list<RegistrationQuestionOptionDraft> $options
     * @param list<string> $roundIds
     */
    public function __construct(
        null|string $label = null,
        null|string $help = null,
        public bool $isRequired = false,
        array $options = [],
        public int $maxPeople = 1,
        public bool $asksTeamName = false,
        public bool $asksPeople = false,
        public bool $onlyChosenRounds = false,
        array $roundIds = [],
        public bool $mayStayOpen = true,
        public null|int $maxNumber = null,
    ) {
        $this->label = self::tidy($label ?? '');
        $this->help = self::tidy($help ?? '', multiline: true);
        $this->options = array_values(array_filter(
            array_map(static fn (RegistrationQuestionOptionDraft $option): RegistrationQuestionOptionDraft => new RegistrationQuestionOptionDraft(self::tidy($option->label) ?? '', $option->id, $option->confirmedLabel), $options),
            static fn (RegistrationQuestionOptionDraft $option): bool => $option->label !== '',
        ));
        $this->roundIds = array_values(array_unique(array_map(strtolower(...), $roundIds)));
    }

    /**
     * @param array<string, bool> $rounds the event's rounds: id => pairs or teams play in it
     *
     * @return list<RegistrationQuestionProblem>
     */
    public function problems(RegistrationQuestionKind $kind, null|RegistrationQuestionPreset $preset, array $rounds): array
    {
        $labels = array_map(static fn (RegistrationQuestionOptionDraft $option): string => $option->label, $this->options);
        $texts = [$this->label ?? '', $this->help ?? '', ...$labels];
        $asksInRounds = $this->onlyChosenRounds || $kind->alwaysNamesItsRounds();
        $wrongRounds = array_filter($this->roundIds, static fn (string $id): bool => isset($rounds[$id]) === false || ($kind === RegistrationQuestionKind::PairOrTeam && $rounds[$id] === false));

        return array_map(RegistrationQuestionProblem::from(...), array_keys(array_filter([
            RegistrationQuestionProblem::WrongPreset->value => $preset !== null && $preset->kind() !== $kind,
            RegistrationQuestionProblem::LabelMissing->value => $this->label === null && $preset === null && $kind !== RegistrationQuestionKind::PairOrTeam,
            RegistrationQuestionProblem::LabelTooLong->value => mb_strlen($this->label ?? '') > RegistrationQuestion::LABEL_MAX_LENGTH,
            RegistrationQuestionProblem::HelpTooLong->value => mb_strlen($this->help ?? '') > RegistrationQuestion::HELP_MAX_LENGTH,
            RegistrationQuestionProblem::TextInvalid->value => array_any($texts, static fn (string $text): bool => CustomValues::isStorableText($text, multiline: true) === false),
            RegistrationQuestionProblem::TooFewOptions->value => $kind->hasOptions() && count($this->options) < RegistrationQuestion::MIN_OPTIONS,
            RegistrationQuestionProblem::TooManyOptions->value => $kind->hasOptions() && count($this->options) > RegistrationQuestion::MAX_OPTIONS,
            RegistrationQuestionProblem::OptionTooLong->value => $kind->hasOptions() && array_any($labels, static fn (string $label): bool => mb_strlen($label) > RegistrationQuestion::OPTION_MAX_LENGTH),
            RegistrationQuestionProblem::OptionTwice->value => $kind->hasOptions() && count(array_unique(array_map(mb_strtolower(...), $labels))) < count($labels),
            RegistrationQuestionProblem::NumberLimitOutOfRange->value => $kind === RegistrationQuestionKind::Number && $this->maxNumber !== null && ($this->maxNumber < 1 || $this->maxNumber > RegistrationQuestion::NUMBER_MAX),
            RegistrationQuestionProblem::PeopleOutOfRange->value => $kind === RegistrationQuestionKind::People && ($this->maxPeople < 1 || $this->maxPeople > RegistrationQuestion::MAX_PEOPLE),
            RegistrationQuestionProblem::AsksNothing->value => $kind === RegistrationQuestionKind::PairOrTeam && $this->asksTeamName === false && $this->asksPeople === false,
            RegistrationQuestionProblem::NeverHasToBeAnswered->value => $this->isRequired && $kind->mayHaveToBeAnswered() === false,
            RegistrationQuestionProblem::NoRound->value => $asksInRounds && $this->roundIds === [],
            RegistrationQuestionProblem::WrongRound->value => $asksInRounds && $wrongRounds !== [],
            RegistrationQuestionProblem::OneRoundOnly->value => $kind === RegistrationQuestionKind::PairOrTeam && count($this->roundIds) > 1,
        ])));
    }

    /**
     * Whether an option somebody chose gets another name, and the organiser did not say that it means the same: "M" made "L"
     * would change what people ordered
     *
     * @param list<RegistrationQuestionOption> $options as they are now
     * @param array<string, int> $people option id => people registered now who chose it
     */
    public function renamesWhatPeopleChose(array $options, array $people): bool
    {
        $options = array_column($options, null, 'id');

        return array_any($this->options, static fn (RegistrationQuestionOptionDraft $option): bool => $option->id !== null
            && ($people[$option->id] ?? 0) > 0
            && ($option->confirmedLabel === null || RegistrationQuestionOption::isSame($option->confirmedLabel, $option->label) === false)
            && ($options[$option->id] ?? null)?->isRenamedBy($option->label) === true);
    }

    private static function tidy(string $text, bool $multiline = false): null|string
    {
        // Broken UTF-8 stays as it is, for problems() to name
        $tidied = $multiline ? str_replace(["\r\n", "\r"], "\n", $text) : preg_replace('/\s+/u', ' ', $text);
        $tidied = trim($tidied ?? $text);

        return $tidied === '' ? null : $tidied;
    }
}
