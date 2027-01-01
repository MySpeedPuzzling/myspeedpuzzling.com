<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One of the organiser's own questions and its rules (docs/features/competitions-management/registration.md "Own questions"):
 * whom it is asked, and which answers it takes. Every limit is here, so a page, a handler and a forged request meet the same.
 */
readonly final class RegistrationQuestion
{
    // An event's questions: asked now, and with those put aside
    public const int MAX_IN_USE = 10;
    public const int MAX_KEPT = 30;

    public const int LABEL_MAX_LENGTH = 120;
    public const int HELP_MAX_LENGTH = 300;

    public const int MIN_OPTIONS = 2;
    public const int MAX_OPTIONS = 20;
    // With those put aside
    public const int MAX_OPTIONS_KEPT = 60;
    public const int OPTION_MAX_LENGTH = 50;

    public const int SHORT_TEXT_MAX_LENGTH = 150;
    public const int LONG_TEXT_MAX_LENGTH = 1000;
    public const int TEAM_NAME_MAX_LENGTH = 100;
    public const int NUMBER_MAX_DIGITS = 6;
    public const int NUMBER_MAX = 999_999;
    public const int MAX_PEOPLE = 10;
    public const int PERSON_NAME_MAX_LENGTH = 100;

    public function __construct(
        public string $id,
        public RegistrationQuestionKind $kind,
        // Null: the words of the preset, or of the pair or team, in the reader's language
        public null|string $label = null,
        public null|string $help = null,
        public bool $isRequired = false,
        /** @var list<RegistrationQuestionOption> with those put aside */
        public array $options = [],
        // People and the pair or team: how many others can be named
        public int $maxPeople = 0,
        public bool $asksTeamName = false,
        public bool $asksPeople = false,
        // Not everybody at the event. A flag, so that no round left never turns into everybody
        public bool $onlyChosenRounds = false,
        /** @var list<string> */
        public array $roundIds = [],
        public bool $isAside = false,
        public null|RegistrationQuestionPreset $preset = null,
        // Where it has to be answered "I don't know yet" is an answer, too
        public bool $mayStayOpen = true,
        // The highest number the organiser takes, null = NUMBER_MAX
        public null|int $maxNumber = null,
    ) {
    }

    /**
     * Its rounds as they count: a pair round the organiser made a solo one since has no pairs to ask about, and where one person
     * registers the whole pair or team they say who it is anyway
     *
     * @param list<RegistrationQuestionRound> $rounds
     *
     * @return list<RegistrationQuestionRound>
     */
    public static function roundsThatCount(RegistrationQuestionKind $kind, array $rounds): array
    {
        return array_values(array_filter(
            $rounds,
            static fn (RegistrationQuestionRound $round): bool => $kind !== RegistrationQuestionKind::PairOrTeam || ($round->category !== RoundCategory::Solo && $round->registersWholeTeams === false),
        ));
    }

    /**
     * The others in the largest pair or team of the rounds - a team round whose size the organiser did not say takes as many as
     * a question may
     *
     * @param list<RegistrationQuestionRound> $rounds
     */
    public static function partnersIn(array $rounds): int
    {
        $partners = array_map(static fn (RegistrationQuestionRound $round): int => $round->partners(), $rounds);

        return $partners === [] ? 0 : max($partners);
    }

    /**
     * Whether a registration, or a round added to one, asks it: with the registration everything about these rounds, with a
     * round added later only what comes with it. Never what the person has answered already.
     *
     * @param list<string> $roundIds the rounds registered for now, where people choose them
     * @param list<string> $heldRoundIds rounds they have already
     */
    public function isAsked(array $roundIds, bool $choosesRounds, bool $isFirstTime, array $heldRoundIds, bool $isAnswered): bool
    {
        return $this->isAside === false
            && $isAnswered === false
            && $this->isAbout($roundIds, $choosesRounds)
            && ($isFirstTime || $this->isAbout($heldRoundIds, $choosesRounds) === false);
    }

    /**
     * Whether it is about somebody in these rounds, also after it was put aside
     *
     * @param list<string> $roundIds their places and waits
     * @param bool $choosesRounds false = nobody at the event says which rounds they play: everybody meets a question for rounds
     */
    public function isAbout(array $roundIds, bool $choosesRounds): bool
    {
        return match (true) {
            $this->onlyChosenRounds === false => true,
            $choosesRounds => array_intersect($this->roundIds, $roundIds) !== [],
            default => $this->roundIds !== [],
        };
    }

    /**
     * Where people do not choose their rounds a question for some of them stands on everybody's form, so nobody has to answer it
     */
    public function hasToBeAnswered(bool $choosesRounds): bool
    {
        return $this->isRequired && $this->kind->mayHaveToBeAnswered() && ($this->onlyChosenRounds === false || $choosesRounds);
    }

    /** What to say when it was left empty - null: it may be */
    public function refusalOfNoAnswer(bool $choosesRounds): null|RegistrationQuestionRefusal
    {
        return match (true) {
            $this->hasToBeAnswered($choosesRounds) === false => null,
            $this->offersNotKnownYet($choosesRounds) => RegistrationQuestionRefusal::MissingOrNotKnown,
            default => RegistrationQuestionRefusal::Missing,
        };
    }

    /**
     * Things change until the event, so a question that has to be answered offers "I don't know yet" - unless the organiser needs
     * the answer at once. Any other question can simply be left empty.
     */
    public function offersNotKnownYet(bool $choosesRounds): bool
    {
        return $this->mayStayOpen && $this->hasToBeAnswered($choosesRounds);
    }

    /**
     * @return list<RegistrationQuestionOption>
     */
    public function offeredOptions(): array
    {
        return array_values(array_filter($this->options, static fn (RegistrationQuestionOption $option): bool => $option->isAside === false));
    }

    /** Given before the organiser lowered the limit: it stays */
    public function isAboveTheLimit(RegistrationOwnAnswer $answer): bool
    {
        return $this->kind === RegistrationQuestionKind::Number && $this->maxNumber !== null && (int) $answer->text > $this->maxNumber;
    }

    /**
     * What was sent as it is kept - empty when it says nothing. A part this kind does not ask for is dropped. Content wins over
     * "I don't know yet": whoever wrote something knows.
     *
     * @param RegistrationOwnAnswer $before the person's own earlier answer: they keep an option that was put aside since, and a number
     *     above a limit that came later
     */
    public function read(RegistrationOwnAnswer $sent, RegistrationOwnAnswer $before = new RegistrationOwnAnswer()): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        $read = $this->readContent($sent, $before);

        return $sent->isNotKnownYet && $this->isRequired && $this->mayStayOpen && $read instanceof RegistrationOwnAnswer && $read->isOpen()
            ? new RegistrationOwnAnswer(isNotKnownYet: true)
            : $read;
    }

    private function readContent(RegistrationOwnAnswer $sent, RegistrationOwnAnswer $before): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        return match ($this->kind) {
            RegistrationQuestionKind::ShortText => self::readText($sent->text, self::SHORT_TEXT_MAX_LENGTH, multiline: false),
            RegistrationQuestionKind::LongText => self::readText($sent->text, self::LONG_TEXT_MAX_LENGTH, multiline: true),
            RegistrationQuestionKind::Number => $this->readNumber($sent->text, $before->text),
            RegistrationQuestionKind::YesNo => match ($sent->text) {
                '', 'yes', 'no' => new RegistrationOwnAnswer($sent->text),
                default => RegistrationQuestionRefusal::ChooseAgain,
            },
            RegistrationQuestionKind::OneOfList, RegistrationQuestionKind::SeveralOfList => $this->readOptions($sent->optionIds, $before->optionIds),
            RegistrationQuestionKind::People => $this->readPeople($sent->people),
            RegistrationQuestionKind::PairOrTeam => $this->readPairOrTeam($sent),
        };
    }

    /**
     * An answer that waited for the confirmation of a registration without an account: what the organiser deleted meanwhile
     * goes, nothing is refused
     */
    public function whatIsLeftOf(RegistrationOwnAnswer $answer): RegistrationOwnAnswer
    {
        $known = array_map(static fn (RegistrationQuestionOption $option): string => $option->id, $this->options);

        return new RegistrationOwnAnswer($answer->text, array_values(array_intersect($answer->optionIds, $known)), $answer->people, $answer->isNotKnownYet);
    }

    private static function readText(string $sent, int $maxLength, bool $multiline): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        // First: a regular expression answers broken UTF-8 with nothing at all
        if (CustomValues::isStorableText($sent, multiline: true) === false) {
            return RegistrationQuestionRefusal::TextInvalid;
        }

        $text = trim($multiline ? str_replace(["\r\n", "\r"], "\n", $sent) : (string) preg_replace('/\s+/u', ' ', $sent));

        return mb_strlen($text) > $maxLength ? RegistrationQuestionRefusal::TextTooLong : new RegistrationOwnAnswer($text);
    }

    private function readNumber(string $sent, string $before): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        if (CustomValues::isStorableText($sent, multiline: true) === false) {
            return RegistrationQuestionRefusal::NumberInvalid;
        }

        // A Japanese keyboard writes full-width digits
        $digits = (string) preg_replace('/\s+/u', '', mb_convert_kana($sent, 'n', 'UTF-8'));

        if ($digits === '') {
            return new RegistrationOwnAnswer();
        }

        if (preg_match('/^0*(\d{1,' . self::NUMBER_MAX_DIGITS . '})$/', $digits, $number) !== 1) {
            return RegistrationQuestionRefusal::NumberInvalid;
        }

        $read = new RegistrationOwnAnswer((string) (int) $number[1]);

        return $this->isAboveTheLimit($read) && $read->text !== $before ? RegistrationQuestionRefusal::NumberTooHigh : $read;
    }

    /**
     * @param list<string> $sent
     * @param list<string> $chosenBefore
     */
    private function readOptions(array $sent, array $chosenBefore): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        $chosen = [];

        // In the order of the list, each once
        foreach ($this->options as $option) {
            if (in_array($option->id, $sent, true) && ($option->isAside === false || in_array($option->id, $chosenBefore, true))) {
                $chosen[] = $option->id;
            }
        }

        if (array_diff($sent, $chosen) !== [] || ($this->kind === RegistrationQuestionKind::OneOfList && count($chosen) > 1)) {
            return RegistrationQuestionRefusal::ChooseAgain;
        }

        return new RegistrationOwnAnswer(optionIds: $chosen);
    }

    /**
     * Whoever was named, the answer is the same: nothing here looks at who the names belong to
     *
     * @param list<RegistrationNamedPerson> $sent
     */
    private function readPeople(array $sent): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        $people = [];

        foreach ($sent as $person) {
            $read = self::readText($person->name, self::PERSON_NAME_MAX_LENGTH, multiline: false);

            if ($read instanceof RegistrationQuestionRefusal) {
                return $read === RegistrationQuestionRefusal::TextTooLong ? RegistrationQuestionRefusal::PersonNameTooLong : $read;
            }

            if ($read->text !== '') {
                $people[] = new RegistrationNamedPerson($read->text, $person->playerId);
            }
        }

        return count($people) > $this->maxPeople ? RegistrationQuestionRefusal::TooManyPeople : new RegistrationOwnAnswer(people: $people);
    }

    /** A name for the pair or team somebody is in already */
    public function readTeamName(string $sent): string|RegistrationQuestionRefusal
    {
        $read = self::readText($sent, self::TEAM_NAME_MAX_LENGTH, multiline: false);

        return $read instanceof RegistrationQuestionRefusal ? $read : $read->text;
    }

    private function readPairOrTeam(RegistrationOwnAnswer $sent): RegistrationOwnAnswer|RegistrationQuestionRefusal
    {
        $name = self::readText($this->asksTeamName ? $sent->text : '', self::TEAM_NAME_MAX_LENGTH, multiline: false);

        if ($name instanceof RegistrationQuestionRefusal) {
            return $name;
        }

        $people = $this->readPeople($this->asksPeople ? $sent->people : []);

        return $people instanceof RegistrationQuestionRefusal ? $people : new RegistrationOwnAnswer($name->text, people: $people->people);
    }
}
