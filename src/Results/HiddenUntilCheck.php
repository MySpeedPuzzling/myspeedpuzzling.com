<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\HiddenUntil;

/**
 * The add form's "Don't show this result yet" read before anything is dispatched: the moment to keep, or the
 * translation key of the reason it is refused.
 */
readonly final class HiddenUntilCheck
{
    private function __construct(
        public null|HiddenUntil $hiddenUntil,
        public null|string $error,
    ) {
    }

    public static function ok(HiddenUntil $hiddenUntil): self
    {
        return new self($hiddenUntil, null);
    }

    public static function refused(string $reason): self
    {
        return new self(null, 'hidden_results.form.error.' . $reason);
    }
}
