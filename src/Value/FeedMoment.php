<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a finish is a big moment on Home's feed (FeedAssembler::momentOf()) - every other finish is an ordinary row
 */
enum FeedMoment: string
{
    // The fastest time on a puzzle with at least FeedWeight::MIN_SOLVERS_RECORD solvers of the same kind
    case Record = 'record';
    // Personal best on the piece count, on any puzzle
    case PersonalBest = 'personal_best';
}
