<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md §4) as it opens - off on a fresh
 * form, what the player chose on a refused submit. Plain `hidden_until[…]` inputs beside the Symfony form.
 */
readonly final class HiddenUntilFormState
{
    public const string INPUT = 'hidden_until';
    public const string MODE_ROUND = 'round';
    public const string MODE_TIME = 'time';

    public function __construct(
        public bool $on,
        public string $mode,
        public null|string $roundId,
        // `datetime-local` value as typed
        public string $at,
        // The player's zone, else the one typed; empty = the browser's (filled by the script)
        public string $timezone,
        // The translation key of what is wrong with it (a refused submit)
        public null|string $error = null,
        // The chosen round's label, so a refused submit shows it before the list has come
        public null|string $roundLabel = null,
    ) {
    }
}
