<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which results Most active counts (docs/features/home-feed/phase-1-community.md): every result the person took part
 * in (solo, pair, team - the default) or their solo results only. The `?kind=` of the full list; All is never in the
 * URL.
 */
enum MostActiveKind: string
{
    case All = 'all';
    case Solo = 'solo';

    public static function fromQuery(mixed $value): self
    {
        if (!is_string($value)) {
            return self::All;
        }

        return self::tryFrom(strtolower($value)) ?? self::All;
    }

    public function isDefault(): bool
    {
        return $this === self::All;
    }
}
