<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One key for every message that changes boxes: moderators decide a few a day, and each decision reads what boxes the
 * same puzzles are in already. The puzzles' own rows are locked too, against a merge running meanwhile.
 */
final class PuzzleBoxLock
{
    public const string KEY = 'puzzle-boxes';
}
