<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * An answer to one of the organiser's own questions as the participants sheet's change `answer` carries it
 * (docs/features/competitions-management/participants-spreadsheet.md §6): null = none, `?` = not known yet, else `=` and the
 * answer - the words, the digits, `yes` / `no`, or the ids of the options with commas between them. One value, so somebody else's
 * change in between is a conflict as in every other cell.
 */
final class SheetAnswerValue
{
    public const string NOT_KNOWN_YET = '?';
    private const string GIVEN = '=';

    public static function of(RegistrationOwnAnswer $answer): null|string
    {
        return match (true) {
            $answer->isNotKnownYet => self::NOT_KNOWN_YET,
            $answer->isOpen() => null,
            $answer->optionIds !== [] => self::GIVEN . implode(',', $answer->optionIds),
            default => self::GIVEN . $answer->text,
        };
    }

    /**
     * As it was sent; whether the question takes it is RegistrationQuestion::read()'s to say. Null: it is no answer at all
     */
    public static function read(RegistrationQuestion $question, null|string $value): null|RegistrationOwnAnswer
    {
        if ($value === null || $value === self::NOT_KNOWN_YET) {
            return new RegistrationOwnAnswer(isNotKnownYet: $value !== null);
        }

        if (str_starts_with($value, self::GIVEN) === false) {
            return null;
        }

        $given = substr($value, strlen(self::GIVEN));

        return match (true) {
            $question->kind->hasOptions() === false => new RegistrationOwnAnswer($given),
            $given === '' => new RegistrationOwnAnswer(),
            default => new RegistrationOwnAnswer(optionIds: explode(',', $given)),
        };
    }

    /**
     * What the organiser wrote, as it is kept - by the rules of the person's own page, except that an organiser may leave a
     * question open that has to be answered: they correct somebody's answer, they do not give it.
     *
     * @param null|string $kept what is there now: an option put aside since stays with whoever chose it, and so does a number above a new limit
     *
     * @return array{value: null|string, reason: null|string} reason = why not (SheetChangeOutcome::QUESTION_REASONS, or `answer_` and a RegistrationQuestionRefusal)
     */
    public static function clean(RegistrationQuestion $question, null|string $value, null|string $kept): array
    {
        $sent = self::read($question, $value);

        if ($sent === null) {
            return ['value' => null, 'reason' => 'answer_' . RegistrationQuestionRefusal::TextInvalid->value];
        }

        $read = $question->read($sent, self::read($question, $kept) ?? new RegistrationOwnAnswer());

        return match (true) {
            $read instanceof RegistrationQuestionRefusal => ['value' => null, 'reason' => 'answer_' . $read->value],
            // The question does not offer "I don't know yet" (any more)
            $sent->isNotKnownYet && $read->isNotKnownYet === false => ['value' => null, 'reason' => 'question_changed'],
            default => ['value' => self::of($read), 'reason' => null],
        };
    }
}
