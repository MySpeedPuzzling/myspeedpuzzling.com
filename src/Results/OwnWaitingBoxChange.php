<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A suggested change of a box the viewer sent and that waits - taken back as a whole, whatever it changes.
 */
readonly final class OwnWaitingBoxChange
{
    /**
     * @param array<string, string> $places Part of the window (WaitingBoxChanges::PLACES) => what they suggested there
     * @param string $line All of it, for the list that stands instead of the form
     * @param null|string $together All of it, for the question before it is taken back; null = one thing
     */
    public function __construct(
        public string $changeRequestId,
        public array $places,
        public string $line,
        public null|string $together,
    ) {
    }
}
