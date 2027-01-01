<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\ParticipantNames\NameInText;

/**
 * What a deleted name is recognised by when an organiser's list brings it again: a hash with the application's secret as
 * its key, so neither the name nor a guess of it can be read from the database. The same for "Jane Doe", "Doe, Jane" and
 * "JANE DOE".
 */
readonly final class DeletedNameKey
{
    public function __construct(
        private string $kernelSecret,
    ) {
    }

    public function of(string $name): string
    {
        $words = preg_split('/[\s,]+/u', ParticipantNameKey::of($name), -1, PREG_SPLIT_NO_EMPTY);
        $words = $words === false ? [] : $words;
        sort($words, SORT_STRING);

        return hash_hmac('sha256', 'deleted-name|' . implode(' ', $words), $this->kernelSecret);
    }

    /**
     * @param string $key of()
     */
    public function finder(string $key): NameInText
    {
        return new NameInText(fn (string $text): bool => hash_equals($key, $this->of($text)));
    }
}
