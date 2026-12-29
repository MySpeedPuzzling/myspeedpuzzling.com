<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What lets out the part of a round's secret puzzle that is still hidden (RoundSecretPuzzle) - as the round stands now, not
 * the reveal chosen for it: a puzzle meant for the stopwatch start waits for the host once a start without the tick runs.
 */
enum SecretPuzzleWaitsFor: string
{
    case Go = 'go';
    // The round's stopwatch start + its reveal delay
    case AfterGo = 'after_go';
    // A known moment (RoundSecretPuzzle::$until)
    case Moment = 'moment';
    // "Reveal now"
    case Host = 'host';
    // This round let it out, another one (or the puzzle's own hide) still keeps it - nobody sees it here either
    case AnotherRound = 'another_round';
    // The picture of an unboxed puzzle
    case Results = 'results';
}
