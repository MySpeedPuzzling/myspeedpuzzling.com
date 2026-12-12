<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which add message a hidden result is released through (docs/features/hidden-results.md): a finished Speed result
 * (AddPuzzleSolvingTime), an unfinished one (AddUnfinishedPuzzleSolvingTime) or a Relax solve (AddPuzzleTracking).
 */
enum HiddenResultKind: string
{
    case Finished = 'finished';
    case Unfinished = 'unfinished';
    case Relax = 'relax';
}
