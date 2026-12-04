<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Roster;

/**
 * Headers of ticketing exports compared tolerantly: case, `_`, repeated spaces, the spacing around `#` (`Order #` =
 * `Order#`) and trailing punctuation (`What is the name of your Team?`) do not matter. Its own rule on purpose -
 * ColumnMapping::normaliseHeader() decides the participant import's columns and stays as it is.
 */
final class RosterHeaders
{
    public static function normalise(string $header): string
    {
        $header = mb_strtolower(trim($header));
        $header = str_replace(['_', "\u{00A0}"], ' ', $header);
        $header = (string) preg_replace('/\s*#\s*/u', '#', $header);
        $header = (string) preg_replace('/[\s?:.!*,;]+$/u', '', $header);

        return trim((string) preg_replace('/\s+/u', ' ', $header));
    }
}
