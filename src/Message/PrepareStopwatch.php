<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StopwatchKind;

/**
 * A stopwatch that does not run yet, with the people it is for
 */
readonly final class PrepareStopwatch
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public null|string $puzzleId,
        /** @var list<string> "#CODE" or the name of a guest, as in the add form */
        public array $people,
        public StopwatchKind $kind = StopwatchKind::Own,
        // As in AddStopwatchPeople
        public bool $isInviting = false,
    ) {
    }
}
