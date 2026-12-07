<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PopularEventKind;

/**
 * A public event or series named by the popular view - re-checked against the public visibility rules on every read
 * (PopularPuzzleVisibility::visibleEvents()). Link: Series -> `competition_series_detail` {slug}, Competition ->
 * `event_detail` {slug}; no slug = no link. The "At events this week" card also shows its logo (or initials), online or
 * its place and first day (a one-time event; a series has no single day) - the chips' events leave them empty.
 */
readonly final class PopularEvent
{
    public function __construct(
        public PopularEventKind $kind,
        public string $id,
        public string $name,
        public null|string $shortcut,
        public null|string $slug,
        public null|string $logo = null,
        public bool $isOnline = false,
        public null|string $location = null,
        public null|DateTimeImmutable $dateFrom = null,
    ) {
    }

    /**
     * Two letters for a card without a logo: the first letters of its first and last word, small words ("of", "and")
     * left out - "Lodge of Lazarus Crowe" = "LC"; one word = its first letter
     */
    public function initials(): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $this->name, -1, PREG_SPLIT_NO_EMPTY);
        $words = $words === false ? [] : $words;
        $significant = array_values(array_filter($words, static fn (string $word): bool => preg_match('/^[\p{Lu}\p{N}]/u', $word) === 1));
        $words = $significant !== [] ? $significant : $words;

        if ($words === []) {
            return '?';
        }

        $first = mb_strtoupper(mb_substr($words[0], 0, 1));

        return count($words) === 1 ? $first : $first . mb_strtoupper(mb_substr($words[count($words) - 1], 0, 1));
    }

    public function key(): string
    {
        return $this->kind->value . ':' . $this->id;
    }
}
