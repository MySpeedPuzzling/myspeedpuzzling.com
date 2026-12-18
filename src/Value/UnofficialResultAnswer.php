<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A host's answer to an unofficial result (venue-parts.md §5 "Who sees what"): accept it as it is, refuse it, or correct
 * the time / pieces / names and accept it so
 */
enum UnofficialResultAnswer: string
{
    case Accept = 'accept';
    case Refuse = 'refuse';
    case Correct = 'correct';
}
