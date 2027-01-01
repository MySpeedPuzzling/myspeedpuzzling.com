<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\ParticipantEmail;

/**
 * An organiser's own id of a person is often made of the name ("jane-doe-us", "JaneDoe7") or is their address. Such an id
 * goes when the name is deleted for good; a number or a code stays.
 */
final class PersonalExternalId
{
    /**
     * One word of the name is enough: "jane-d" still says it is Jane. An id taken for a name by mistake costs nothing - the
     * next import finds the person by DeletedNameKey.
     */
    public static function saysWhoItIs(string $externalId, string $name): bool
    {
        if (is_string(ParticipantEmail::read($externalId))) {
            return true;
        }

        $inId = self::words($externalId);
        $wholeId = implode('', $inId);
        $inName = self::words($name);
        $wholeName = implode('', $inName);

        if ($wholeId === '' || $wholeName === '') {
            return false;
        }

        return $wholeId === $wholeName || array_any(
            $inName,
            static fn (string $word): bool => (mb_strlen($word) >= 2 && in_array($word, $inId, true))
                || (mb_strlen($word) >= 3 && str_contains($wholeId, $word)),
        );
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{M}]+/u', ParticipantNameKey::of($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }
}
