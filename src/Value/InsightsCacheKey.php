<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a cached Insights part of one player is valid for (InsightsCache): the batch generation, the fingerprint of
 * the player's own data, and the viewer's blocks and private-profile allow list (they change who is named).
 */
readonly final class InsightsCacheKey
{
    /**
     * Bump with every change of what a cached part holds (a result class's shape or a calculation): entries of the
     * old format are never asked for again - an older object unserialized into a newer class would miss properties.
     * 2: the residual takes your own repeat gain out, the improvement curve's "on an average puzzle" line (2026-12-12).
     * 3: the pairs frame carries "How you do together" (InsightsPairsFrame), GroupSynergy without the effect (2026-12-12).
     * 4: LineUpSynergy knows when they last puzzled together and whether the viewer archived them (2026-12-22).
     * 5: InsightsPuzzleRef knows the shape of the puzzle's picture (2026-12-25).
     */
    public const int FORMAT = 5;

    public function __construct(
        public string $playerId,
        public int $generation,
        public string $fingerprint,
        public string $viewer,
    ) {
    }

    /**
     * @param array<string, null|bool|float|int|string> $context the part's own inputs: filters, membership
     */
    public function for(string $part, array $context = []): string
    {
        ksort($context);

        return 'insights.v' . self::FORMAT . '.' . $part . '.' . $this->playerId . '.' . $this->generation . '.' . $this->fingerprint . '.' . $this->viewer
            . ($context !== [] ? '.' . substr(sha1(serialize($context)), 0, 16) : '');
    }
}
