<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * Where one review item stands right now (GetModerationItemDecision) - still waiting, or who decided it and when. What a
 * reviewer who came later reads (DecidedMeanwhile), and what tells the presence heartbeat to stop.
 */
readonly final class ModerationItemDecision
{
    public const string GONE = 'gone';

    public function __construct(
        public bool $waiting,
        // PuzzleReportStatus value, 'approved' for a new puzzle, or GONE - a new puzzle merged into another one or removed
        public string $status,
        public null|string $deciderId,
        public null|string $deciderName,
        public null|string $deciderCode,
        public null|DateTimeImmutable $decidedAt,
    ) {
    }

    public function deciderLabel(): null|string
    {
        if ($this->deciderName !== null && $this->deciderName !== '') {
            return $this->deciderName;
        }

        return $this->deciderCode !== null ? '#' . $this->deciderCode : null;
    }
}
