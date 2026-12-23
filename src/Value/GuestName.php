<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The name somebody without an account registers with (docs/features/competitions-management/registration.md "Without an
 * account"). It is shown on the event's list, so a name carrying a web or e-mail address is refused.
 */
final class GuestName
{
    public const int MAX_LENGTH = 100;

    private const string ADDRESS = '~://|\bwww\.|@|[\p{L}\d-]{2,}\.(?:com|net|org|info|biz|ru|io|me|shop|store|xyz|top|online|site|club|link|live|app|eu|cz|de|fr|es|jp|uk)\b~iu';

    /**
     * @return null|string the tidied name, null = not one
     */
    public static function read(string $value): null|string
    {
        // Line breaks and other invisible characters too: one line, single spaces
        $name = preg_replace('/[\s\p{C}\p{Z}]+/u', ' ', $value);
        $name = $name === null ? '' : trim($name);

        if ($name === '' || mb_strlen($name) > self::MAX_LENGTH || preg_match('/\p{L}/u', $name) !== 1) {
            return null;
        }

        // `=…`, `+…`, `-…`, `@…` become a formula where the organiser pastes the list into a spreadsheet
        return preg_match('/^[=+\-@]/', $name) === 1 || preg_match(self::ADDRESS, $name) === 1 ? null : $name;
    }
}
