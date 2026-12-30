<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What is wrong with an answer to one of the organiser's own questions - never the answer itself: this goes into messages of
 * exceptions
 */
enum RegistrationQuestionRefusal: string
{
    case Missing = 'missing';
    // The same where "I don't know yet" would do
    case MissingOrNotKnown = 'missing_or_not_known';
    // Characters no database or spreadsheet takes
    case TextInvalid = 'text_invalid';
    case TextTooLong = 'text_too_long';
    case NumberInvalid = 'number_invalid';
    // Above the organiser's limit, which stands at the field
    case NumberTooHigh = 'number_too_high';
    // An option that is not offered (any more), or two where one is asked
    case ChooseAgain = 'choose_again';
    case TooManyPeople = 'too_many_people';
    case PersonNameTooLong = 'person_name_too_long';
    // Of the pair or team they are in, by somebody else in it or the organisers, since the page was opened. The page says the name
    // that is there now (RegistrationQuestionField::errorParameters())
    case TeamNameChanged = 'team_name_changed';
    // The same, and nobody has named it now
    case TeamNameEmptied = 'team_name_emptied';
    // Its round has begun or it has a result
    case TeamNameClosed = 'team_name_closed';

    /** The part of a form a question is, and the id its mistakes are linked to */
    public static function fieldOf(string $questionId): string
    {
        return 'own-' . $questionId;
    }

    public function message(): string
    {
        return 'registration_question.refusal.' . $this->value;
    }
}
