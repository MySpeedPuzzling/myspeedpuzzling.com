<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The piece-count filter of Customize feed (D18): every count belongs to exactly one bucket
 */
enum FeedPieceBucket: string
{
    case Under500 = 'under_500';
    case From500 = '500_999';
    case From1000 = '1000_1499';
    case From1500 = '1500_plus';

    public static function of(int $pieces): self
    {
        return match (true) {
            $pieces < 500 => self::Under500,
            $pieces < 1000 => self::From500,
            $pieces < 1500 => self::From1000,
            default => self::From1500,
        };
    }

    /**
     * Boolean SQL over an integer column
     */
    public function sqlCondition(string $column): string
    {
        return match ($this) {
            self::Under500 => "{$column} < 500",
            self::From500 => "({$column} >= 500 AND {$column} < 1000)",
            self::From1000 => "({$column} >= 1000 AND {$column} < 1500)",
            self::From1500 => "{$column} >= 1500",
        };
    }
}
