<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The fixed set of colours a collection can wear (docs/features/collections/types-and-look.md "Look"). A white icon reads
 * on every one of them at 4.5:1 or more (CollectionColorTest computes it) - coral of the mock-up was darkened for that.
 */
enum CollectionColor: string
{
    case Coral = 'coral';
    case Orange = 'orange';
    case Gold = 'gold';
    case Green = 'green';
    case Teal = 'teal';
    case Blue = 'blue';
    case Indigo = 'indigo';
    case Purple = 'purple';
    case Pink = 'pink';
    case Grey = 'grey';

    public function hex(): string
    {
        return match ($this) {
            self::Coral => '#d23a3e',
            self::Orange => '#b4530a',
            self::Gold => '#8f6a00',
            self::Green => '#1f8354',
            self::Teal => '#1d7f8c',
            self::Blue => '#2173c9',
            self::Indigo => '#4e54c8',
            self::Purple => '#8744b8',
            self::Pink => '#c9317a',
            self::Grey => '#5b6579',
        };
    }
}
