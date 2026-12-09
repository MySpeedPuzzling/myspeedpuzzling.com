<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * Why a puzzle is under a division's "Puzzles this season" (LeagueDivisionPuzzles): a night mapped to that division
 * only, a result of one of its teams on a shared night, or the organiser's choice. Closed - the internal API's `source`.
 */
enum LeagueDivisionPuzzleSource: string
{
    case Night = 'night';
    case Results = 'results';
    case Choice = 'choice';
}
