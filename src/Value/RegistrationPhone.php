<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A phone number given at a registration to an event (docs/features/competitions-management/registration.md "Phone number"),
 * read the same way by the registration forms and the participants sheet. People write numbers in many ways, and organisers
 * only call them: it is kept as written, and refused only when it cannot be a number.
 */
final class RegistrationPhone
{
    public const int MAX_LENGTH = 32;

    // Of a whole number: a short local one, an international one with 00 and a (0) in it
    private const int MIN_DIGITS = 6;
    private const int MAX_DIGITS = 18;

    /**
     * @return null|string|false null = no number (an empty field), false = not a number, else as it is kept
     */
    public static function read(null|string $value): null|string|false
    {
        $phone = self::canonicalize($value ?? '');

        if ($phone === '') {
            return null;
        }

        $digits = strlen((string) preg_replace('/\D/', '', $phone));

        return mb_strlen($phone) <= self::MAX_LENGTH
            && preg_match('~^[0-9+ ()./-]+$~', $phone) === 1
            && $digits >= self::MIN_DIGITS
            && $digits <= self::MAX_DIGITS
                ? $phone
                : false;
    }

    /** Full-width digits and brackets, dashes of every kind (a Japanese keyboard writes ー or −) and spaces become plain ones */
    public static function canonicalize(string $value): string
    {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_KC);
        $plain = preg_replace(['/[\p{Pd}−ー]/u', '/[\s\p{Cf}]+/u'], ['-', ' '], $normalized !== false ? $normalized : $value);

        return trim($plain ?? $value);
    }
}
