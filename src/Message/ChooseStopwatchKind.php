<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StopwatchKind;

/**
 * One puzzle together, or everybody at their own pace. Only before the first Start
 */
readonly final class ChooseStopwatchKind
{
    public function __construct(
        public UuidInterface $stopwatchId,
        public string $userId,
        public StopwatchKind $kind,
    ) {
    }
}
