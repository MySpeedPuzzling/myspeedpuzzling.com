<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The share images of a "Puzzled" year (docs/features/puzzled-2026.md "Share images", PuzzledCardRenderer): the 9:16
 * Story for Instagram / WhatsApp status and the 1200×630 og image a chat app shows for a link. Collectible card,
 * Receipt and Colour poster come later (M4) as cases of their own.
 */
enum PuzzledCardVariant: string
{
    case Story = 'story';
    case Og = 'og';

    public function width(): int
    {
        return match ($this) {
            self::Story => 1080,
            self::Og => 1200,
        };
    }

    public function height(): int
    {
        return match ($this) {
            self::Story => 1920,
            self::Og => 630,
        };
    }
}
