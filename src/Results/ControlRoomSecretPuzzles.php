<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The secret puzzles in an online round's control room: a line for each, and "Reveal … at GO" with the list it confirms.
 */
readonly final class ControlRoomSecretPuzzles
{
    /**
     * @param list<RoundSecretPuzzle> $puzzles
     * @param list<StopwatchRevealPuzzle> $atStart the ones a ticked start lets out - empty: no tick, no "Test start"
     * @param null|string $atStartHash SecretRevealPreview::stopwatchStartHash(), null without a list
     */
    public function __construct(
        public array $puzzles,
        public array $atStart,
        public null|string $atStartHash,
        // RoundPuzzlesNow::$nextRevealAtMs - the page's script reads the rows again then
        public null|int $nextRevealAtMs,
    ) {
    }
}
