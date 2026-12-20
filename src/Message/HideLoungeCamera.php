<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * The person turns their camera off for the lounge of `scope` (venue-parts.md §4 "As built: F2") - kept as their choice
 * (`byPerson`) - or their Done was undone (solving again, LoungeSolvingAgain: `byPerson` false, the row goes, nothing of
 * a choice remembered), or another device took over their entry's camera (`unlessFromDevice`, LoungeCameraTakenOver: a
 * camera turned on from any other device goes off, kept as their Off). A host's stop stays (it is not theirs to lift). Under the lounge's lock; answers whether anything
 * changed. `solvedInAdvance`: the rule of a round recorded in advance took it off, not their tap (OnlineLoungeCamera::takenOff()).
 */
readonly final class HideLoungeCamera implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public string $scope,
        public string $participantId,
        public bool $byPerson = true,
        public null|string $unlessFromDevice = null,
        public bool $solvedInAdvance = false,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
