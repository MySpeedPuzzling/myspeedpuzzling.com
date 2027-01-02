<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;

readonly final class AddStopwatchPeople
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        /** @var list<string> "#CODE" or the name of a guest, as in the add form */
        public array $people,
        // Tell them too. Where everybody has their own clock they are told anyway (StopwatchInvitations)
        public bool $isInviting = false,
    ) {
    }
}
