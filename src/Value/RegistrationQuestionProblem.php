<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a question the organiser writes cannot be saved
 */
enum RegistrationQuestionProblem: string
{
    case LabelMissing = 'label_missing';
    case LabelTooLong = 'label_too_long';
    case HelpTooLong = 'help_too_long';
    case TextInvalid = 'text_invalid';
    case TooFewOptions = 'too_few_options';
    case TooManyOptions = 'too_many_options';
    case OptionTooLong = 'option_too_long';
    case OptionTwice = 'option_twice';
    // Another name for what somebody chose: the same thing in other words, or another option? (RegistrationQuestionOptionDraft::$confirmedLabel)
    case ChosenOptionRenamed = 'chosen_option_renamed';
    case NumberLimitOutOfRange = 'number_limit_out_of_range';
    case PeopleOutOfRange = 'people_out_of_range';
    // A pair or team question with neither the name nor the people
    case AsksNothing = 'asks_nothing';
    case NeverHasToBeAnswered = 'never_has_to_be_answered';
    case NoRound = 'no_round';
    // Of another event, or no pair or team round where the question is about one
    case WrongRound = 'wrong_round';
    /** Whoever plays in two of them has two partners or teams to name, and one answer */
    case OneRoundOnly = 'one_round_only';
    /** There is a pair or team question for it, perhaps one no longer asked */
    case RoundAskedAlready = 'round_asked_already';
    case WrongPreset = 'wrong_preset';
    case TooManyQuestions = 'too_many_questions';
    // With those put aside: one of them has to be deleted
    case TooManyKept = 'too_many_kept';
    // Only a question put aside can be deleted
    case StillAsked = 'still_asked';

    /** Of the list people choose from, of a number, or of how many people can be named */
    public function isOfTheKind(): bool
    {
        return in_array($this, [self::TooFewOptions, self::TooManyOptions, self::OptionTooLong, self::OptionTwice, self::NumberLimitOutOfRange, self::PeopleOutOfRange], true);
    }
}
