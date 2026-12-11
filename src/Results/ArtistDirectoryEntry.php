<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One artist of the public A-Z list (route `artists`) - only artists with a puzzle that is not kept secret.
 */
readonly final class ArtistDirectoryEntry
{
    /**
     * Names not starting with a Latin letter (digits, Japanese, symbols) are listed under this heading.
     */
    public const string OTHER_LETTER = '#';

    /**
     * @param string $letter A–Z (accents stripped) or OTHER_LETTER
     */
    public function __construct(
        public string $name,
        public string $slug,
        public string $letter,
        public int $puzzlesCount,
        /** @var list<string> The artist's other names - the search finds it by them too */
        public array $otherNames = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public static function otherNamesFromJson(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    /**
     * Every name, main first - what the list's search looks in.
     *
     * @return list<string>
     */
    public function allNames(): array
    {
        return [$this->name, ...$this->otherNames];
    }
}
