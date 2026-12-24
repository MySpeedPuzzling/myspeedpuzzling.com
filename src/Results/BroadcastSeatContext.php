<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;
use SpeedPuzzling\Web\Value\BroadcastProgram;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;

/**
 * An open commentator seat (BroadcastSeatAccess): the seat and the program it watches - the seat's own day, the event's
 * "Broadcast" switch-on time for the wall rule. `program->tokenHash` is the seat link's hash (empty for a host's seat):
 * never used for a key of the program page.
 */
final readonly class BroadcastSeatContext
{
    public function __construct(
        public OnlineBroadcastSeat $seat,
        public BroadcastProgram $program,
    ) {
    }

    public function video(): string
    {
        return LiveVideoIdentity::commentator($this->seat->publicId);
    }
}
