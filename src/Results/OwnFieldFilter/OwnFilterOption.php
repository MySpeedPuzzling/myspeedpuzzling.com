<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OwnFieldFilter;

/**
 * One value a player's own field can be filtered by (docs/features/own-field-filters.md): the token of the address,
 * the label the player reads, and the value as SQL compares it (`custom_values ->> field` - a tag folded to lower
 * case, yes/no as `true` / `false`, a rating as `1`-`5`). The raw value is bound as a parameter, never written into an
 * address or a log.
 */
readonly final class OwnFilterOption
{
    public function __construct(
        public string $token,
        public string $label,
        public null|string $raw,
    ) {
    }

    public function isNotFilled(): bool
    {
        return $this->raw === null;
    }
}
