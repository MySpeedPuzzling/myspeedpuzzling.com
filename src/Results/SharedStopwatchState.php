<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * One clock on several phones, as each of them asks for it. No names: the page has those its reader may see, by the ids of the rows
 */
readonly final class SharedStopwatchState
{
    /** In the place of a row's id, the owner has none */
    public const string OWNER = 'owner';

    public function __construct(
        // Another one than was asked for: "Back to 0:00" went on with it
        public string $stopwatchId,
        public StopwatchStatus $status,
        public int $laps,
        // The finished laps
        public int $totalMs,
        // Since when the running one runs, by the server's clock. Null: it stands
        public null|int $lastStartAtMs,
        // It runs as if the last Stop had not been ("Still puzzling, keep going"): its moment is that of the Stop, not of the tap
        public bool $keepsGoing,
        // The last tap that counted, the next one names it. Null: none since somebody joined
        public null|string $tapId,
        // Null: they are not in it any more
        public null|string $tappedBy,
        public null|int $tappedAtMs,
        // How long after it the server heard of it
        public null|int $tapLateMs,
        public null|string $savedBy,
        // Another one as soon as its name, its puzzle or its people are: what the page draws and no other field here says
        public string $mark,
    ) {
    }
}
