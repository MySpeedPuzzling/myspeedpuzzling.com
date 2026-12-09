<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The four looks a player picks for their "Puzzled" share card on the share step (PuzzledCardRenderer draws them in
 * one layout): Light ("Aurora on white"), Dark ("Navy glow"), Colour ("Coral to rose") and Covers ("From my puzzles":
 * a soft colour mesh of the card's own covers' colours (PuzzledCardBackdrop) - the default; a card without a single cover picture is drawn as
 * Light, and the share step does not offer it).
 */
enum PuzzledCardStyle: string
{
    case Light = 'light';
    case Dark = 'dark';
    case Colour = 'colour';
    case Covers = 'covers';

    public const string ROUTE_REQUIREMENT = 'light|dark|colour|covers';

    public static function default(): self
    {
        return self::Covers;
    }

    /**
     * White ink on the background (Dark, Colour, Covers) - Light has navy ink
     */
    public function isDark(): bool
    {
        return $this !== self::Light;
    }
}
