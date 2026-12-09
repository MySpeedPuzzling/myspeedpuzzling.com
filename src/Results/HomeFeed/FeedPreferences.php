<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;

/**
 * The viewer's Customize feed as the read side sees it (GetFeedSettings): every default for guests and players who never
 * changed anything (no row)
 */
readonly final class FeedPreferences
{
    /**
     * @param array<string, bool> $kinds
     * @param null|list<FeedPieceBucket> $pieceBuckets null = every bucket
     * @param list<string> $hiddenPlayerIds
     * @param list<string> $dismissedBeaten feed_event ids
     */
    public function __construct(
        public FeedFinishesFrom $finishesFrom = FeedFinishesFrom::Everyone,
        public array $kinds = [],
        public null|array $pieceBuckets = null,
        public array $hiddenPlayerIds = [],
        public array $dismissedBeaten = [],
        public null|DateTimeImmutable $seenUntilAt = null,
        public int $settingsVersion = 0,
        public bool $rankingOptedOut = false,
        // The chip Home opens on, null = All (never for guests)
        public null|FeedChip $lastChip = null,
    ) {
    }

    public function isOn(FeedCardKind $kind): bool
    {
        return $this->kinds[$kind->value] ?? $kind->enabledByDefault($this->rankingOptedOut);
    }

    public function hasPieceBucket(FeedPieceBucket $bucket): bool
    {
        return $this->pieceBuckets === null || in_array($bucket, $this->pieceBuckets, true);
    }

    /**
     * Nothing personal: the default view everybody shares
     */
    public function isDefault(): bool
    {
        foreach (FeedCardKind::cases() as $kind) {
            if ($this->isOn($kind) !== $kind->enabledByDefault(false)) {
                return false;
            }
        }

        return $this->finishesFrom === FeedFinishesFrom::Everyone && $this->pieceBuckets === null && $this->hiddenPlayerIds === [];
    }
}
