<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a registration lacks of RegistrationQuestions. The pages say message() at field().
 */
enum RegistrationAnswerRefusal: string
{
    case PrivacyNotTicked = 'privacy_not_ticked';
    case PhoneMissing = 'phone_missing';
    case PhoneInvalid = 'phone_invalid';

    /** The part of the form it is said at */
    public function field(): string
    {
        return match ($this) {
            self::PrivacyNotTicked => 'privacy',
            self::PhoneMissing, self::PhoneInvalid => 'phone',
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::PrivacyNotTicked => 'registration_privacy.refusal.privacy_not_ticked',
            self::PhoneMissing => 'registration_phone.refusal.missing',
            self::PhoneInvalid => 'registration_phone.refusal.invalid',
        };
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
