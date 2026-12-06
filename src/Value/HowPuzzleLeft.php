<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a puzzle left the player's home, kept on its "Previously owned" entry (previously_owned_puzzle.how,
 * docs/features/collections/home-collection/README.md "Selling and swapping").
 */
enum HowPuzzleLeft: string
{
    case Sold = 'sold';
    case Swapped = 'swapped';
}
