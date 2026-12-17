<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * The table the rules on the settings page would give (RankingSettingsPreviewer) - nothing is saved.
 */
readonly final class RankingSettingsPreview
{
    /**
     * @param array<string, string> $names person id => name
     * @param int $waiting lines that count for nobody until the organiser says whose they are
     */
    public function __construct(
        public RankingTable $table,
        public array $names,
        public int $waiting,
    ) {
    }
}
