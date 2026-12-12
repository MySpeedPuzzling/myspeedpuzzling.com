<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Insights\GroupLineUpEstimateSource;
use SpeedPuzzling\Web\Services\Insights\LineUpEstimateSource;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;

/**
 * The forward path's stand-in for the UI tests (docs/features/pair-team-predictions/README.md): realistic estimates -
 * a line-up with results together is measured, a new one / one with guests / a thin team is rough - and one cheap
 * statement per call (`line_up_estimates_fake`), so a statement budget means what it will mean with the real source.
 * `silent` answers nothing (the "no estimate together yet" state); `real` hands every call to the forward path
 * (GroupLineUpEstimateSource - the statement budgets are measured with it too).
 */
final class FakeLineUpEstimateSource implements LineUpEstimateSource
{
    public const string STATEMENT_MARKER = 'line_up_estimates_fake';

    public bool $silent = false;

    /** @var list<string> Team ids (or "new") of every call, in order */
    public array $calls = [];

    public bool $real = false;

    public function __construct(
        readonly private Connection $connection,
        readonly private GroupLineUpEstimateSource $forwardPath,
    ) {
    }

    public function estimatesFor(PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): array
    {
        $this->calls[] = $lineUp->teamId ?? 'new';

        if ($this->real) {
            return $this->forwardPath->estimatesFor($viewer, $lineUp, $puzzleIds);
        }

        $this->connection->executeQuery('SELECT 1 AS ' . self::STATEMENT_MARKER);

        return $this->silent ? [] : $this->make($lineUp, $puzzleIds);
    }

    /**
     * Like the forward path: one statement for all the line-ups, keyed by the line-up's index, one without an estimate
     * missing
     */
    public function estimatesForLineUps(PlayerProfile $viewer, array $lineUps, string $puzzleId): array
    {
        foreach ($lineUps as $lineUp) {
            $this->calls[] = $lineUp->teamId ?? 'new';
        }

        if ($this->real) {
            return $this->forwardPath->estimatesForLineUps($viewer, $lineUps, $puzzleId);
        }

        $this->connection->executeQuery('SELECT 1 AS ' . self::STATEMENT_MARKER);

        if ($this->silent) {
            return [];
        }

        $estimates = [];

        foreach ($lineUps as $index => $lineUp) {
            $estimates[$index] = $this->make($lineUp, [$puzzleId])[$puzzleId];
        }

        return $estimates;
    }

    /**
     * @param list<string> $puzzleIds
     *
     * @return array<string, LineUpEstimate>
     */
    private function make(LineUp $lineUp, array $puzzleIds): array
    {
        $rough = $lineUp->isNew() || $lineUp->guestCount > 0 || ($lineUp->size > 2 && $lineUp->resultsTogether < 5);
        $estimates = [];

        foreach ($puzzleIds as $puzzleId) {
            // 30-70 min, stable per puzzle and line-up, faster for bigger line-ups
            $seconds = (int) round((1800 + crc32($puzzleId . ($lineUp->teamId ?? '')) % 2400) / max(1.0, $lineUp->size * 0.6));
            $spread = $rough ? 0.35 : 0.12;

            $estimates[$puzzleId] = new LineUpEstimate(
                puzzleId: $puzzleId,
                predictedSeconds: $seconds,
                range50Low: (int) round($seconds * (1 - $spread)),
                range50High: (int) round($seconds * (1 + $spread)),
                range80Low: (int) round($seconds * (1 - $spread * 2)),
                range80High: (int) round($seconds * (1 + $spread * 2)),
                rough: $rough,
                // A thin team rests on its few results together and is still rough - never "measured" (D5)
                basis: $lineUp->resultsTogether > 0 ? LineUpEstimateBasis::Together : LineUpEstimateBasis::Members,
                resultsTogether: $lineUp->resultsTogether,
            );
        }

        return $estimates;
    }
}
