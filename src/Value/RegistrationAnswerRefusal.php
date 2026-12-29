<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a registration lacks of RegistrationQuestions. The pages say `registration_privacy.refusal.<value>` at field().
 */
enum RegistrationAnswerRefusal: string
{
    case PrivacyNotTicked = 'privacy_not_ticked';

    /** The part of the form it is said at */
    public function field(): string
    {
        return match ($this) {
            self::PrivacyNotTicked => 'privacy',
        };
    }

    public function message(): string
    {
        return 'registration_privacy.refusal.' . $this->value;
    }

    /**
     * @param list<self> $refusals
     *
     * @return array<string, string> field => translation key
     */
    public static function messages(array $refusals): array
    {
        return array_column(array_map(static fn (self $refusal): array => [$refusal->field(), $refusal->message()], $refusals), 1, 0);
    }
}
