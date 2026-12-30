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
    case PeopleOutOfRange = 'people_out_of_range';
    // A pair or team question with neither the name nor the people
    case AsksNothing = 'asks_nothing';
    case NeverHasToBeAnswered = 'never_has_to_be_answered';
    case NoRound = 'no_round';
    // Of another event, or no pair or team round where the question is about one
    case WrongRound = 'wrong_round';
    /** Whoever plays in two of them has two partners or teams to name, and one answer */
    case OneRoundOnly = 'one_round_only';
    case WrongPreset = 'wrong_preset';
    case TooManyQuestions = 'too_many_questions';
    // Only a question put aside can be deleted
    case StillAsked = 'still_asked';
}
