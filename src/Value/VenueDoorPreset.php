<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The three ready-made doors of the online venue and "Custom" (VenueDoorPolicy::preset()) - never stored: a policy is
 * a preset when every switch is that preset's
 */
enum VenueDoorPreset: string
{
    case MostSecure = 'secure';
    case Balanced = 'balanced';
    case MostConvenient = 'convenient';
    case Custom = 'custom';

    /**
     * @return list<self> the ones an organiser picks
     */
    public static function offered(): array
    {
        return [self::MostSecure, self::Balanced, self::MostConvenient];
    }

    public function policy(): null|VenueDoorPolicy
    {
        return match ($this) {
            self::MostSecure => VenueDoorPolicy::mostSecure(),
            self::Balanced => VenueDoorPolicy::balanced(),
            self::MostConvenient => VenueDoorPolicy::mostConvenient(),
            self::Custom => null,
        };
    }
}
